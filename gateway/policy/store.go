package main

import (
	"context"
	"errors"
	"fmt"

	"github.com/redis/go-redis/v9"
	"github.com/redis/go-redis/v9/maintnotifications"
)

// Store is the policy service's only view of Redis. Tests substitute a
// fault-injecting implementation (PS-01).
type Store interface {
	// GetRecord returns the API key record at key. found=false with a nil
	// error means the key does not exist.
	GetRecord(ctx context.Context, key string) (val string, found bool, err error)
	// Hit runs the rate-limit script on key and returns {count, pttl_ms}.
	Hit(ctx context.Context, key string, ttlMs int64) (count, pttlMs int64, err error)
	// SetNX runs SET key 1 NX PX ttlMs (webhook replay marker, §16.7 W10/W11).
	// set=false with a nil error means the key already existed.
	SetNX(ctx context.Context, key string, ttlMs int64) (set bool, err error)
}

type redisStore struct {
	c      *redis.Client
	script *redis.Script
}

func newRedisClient(c *config) *redis.Client {
	return redis.NewClient(&redis.Options{
		Addr:     c.redisAddr,
		Username: c.redisUser,
		Password: c.redisPass,
		DB:       0,
		// GATEWAY_CONTRACT §13.6.1: no retries. In go-redis v9, 0 means
		// "default (3)"; -1 disables retries.
		MaxRetries:            -1,
		DialTimeout:           c.redisTimeout,
		ReadTimeout:           c.redisTimeout,
		WriteTimeout:          c.redisTimeout,
		PoolTimeout:           c.redisTimeout,
		PoolSize:              c.poolSize,
		ContextTimeoutEnabled: true,
		// No CLIENT MAINT_NOTIFICATIONS handshake (not in the ACL, and there is
		// no cluster to be notified about).
		MaintNotificationsConfig: &maintnotifications.Config{Mode: maintnotifications.ModeDisabled},
	})
}

func newRedisStore(c *redis.Client) *redisStore {
	return &redisStore{c: c, script: redis.NewScript(rateLimitScript)}
}

func (s *redisStore) GetRecord(ctx context.Context, key string) (string, bool, error) {
	v, err := s.c.Get(ctx, key).Result()
	if errors.Is(err, redis.Nil) {
		return "", false, nil
	}
	if err != nil {
		return "", false, err
	}
	return v, true, nil
}

// Hit uses EVALSHA and falls back to EVAL on NOSCRIPT (redis.Script.Run).
func (s *redisStore) Hit(ctx context.Context, key string, ttlMs int64) (int64, int64, error) {
	res, err := s.script.Run(ctx, s.c, []string{key}, ttlMs).Int64Slice()
	if err != nil {
		return 0, 0, err
	}
	if len(res) != 2 {
		return 0, 0, fmt.Errorf("rate-limit script returned %d values", len(res))
	}
	return res[0], res[1], nil
}

// SetNX sends exactly SET key 1 NX PX ttlMs (go-redis's SetNX helper would
// switch to EX for whole seconds). A nil reply means the key existed.
func (s *redisStore) SetNX(ctx context.Context, key string, ttlMs int64) (bool, error) {
	v, err := s.c.Do(ctx, "set", key, "1", "NX", "PX", ttlMs).Result()
	if errors.Is(err, redis.Nil) {
		return false, nil
	}
	if err != nil {
		return false, err
	}
	if v != "OK" {
		return false, fmt.Errorf("SET NX returned %v", v)
	}
	return true, nil
}
