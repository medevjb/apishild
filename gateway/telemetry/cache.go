package main

import (
	"container/list"
	"time"
)

// Route attribution cache (GATEWAY_CONTRACT §14.5 step 3, ADR-0017 §14).
//
// Positive entries never expire: a route's environment never changes and
// route rows are never hard-deleted, so route_id -> (environment, organization)
// is immutable. Misses are cached negatively for negativeTTL. Both sides are
// LRU-bounded to the configured size. Used only by the single writer
// goroutine, so it needs no lock.

const negativeTTL = 60 * time.Second

type routeOwner struct {
	environmentID  uuid16
	organizationID uuid16
}

type cacheEntry struct {
	id      uuid16
	owner   routeOwner
	expires time.Time // zero for positive entries
}

type lru struct {
	max   int
	ll    *list.List
	items map[uuid16]*list.Element
}

func newLRU(max int) *lru {
	return &lru{max: max, ll: list.New(), items: make(map[uuid16]*list.Element, max)}
}

func (c *lru) get(id uuid16) (*cacheEntry, bool) {
	el, ok := c.items[id]
	if !ok {
		return nil, false
	}
	c.ll.MoveToFront(el)
	return el.Value.(*cacheEntry), true
}

func (c *lru) put(e *cacheEntry) {
	if el, ok := c.items[e.id]; ok {
		el.Value = e
		c.ll.MoveToFront(el)
		return
	}
	c.items[e.id] = c.ll.PushFront(e)
	for c.ll.Len() > c.max {
		last := c.ll.Back()
		c.ll.Remove(last)
		delete(c.items, last.Value.(*cacheEntry).id)
	}
}

func (c *lru) remove(id uuid16) {
	if el, ok := c.items[id]; ok {
		c.ll.Remove(el)
		delete(c.items, id)
	}
}

func (c *lru) len() int { return c.ll.Len() }

type routeCache struct {
	pos *lru
	neg *lru
	now func() time.Time
}

func newRouteCache(size int, now func() time.Time) *routeCache {
	return &routeCache{pos: newLRU(size), neg: newLRU(size), now: now}
}

// lookup returns (owner, known, cached). cached=false means the id must be
// resolved against the database.
func (c *routeCache) lookup(id uuid16) (routeOwner, bool, bool) {
	if e, ok := c.pos.get(id); ok {
		return e.owner, true, true
	}
	if e, ok := c.neg.get(id); ok {
		if c.now().Before(e.expires) {
			return routeOwner{}, false, true
		}
		c.neg.remove(id)
	}
	return routeOwner{}, false, false
}

func (c *routeCache) storeHit(id uuid16, o routeOwner) {
	c.neg.remove(id)
	c.pos.put(&cacheEntry{id: id, owner: o})
}

func (c *routeCache) storeMiss(id uuid16) {
	c.neg.put(&cacheEntry{id: id, expires: c.now().Add(negativeTTL)})
}
