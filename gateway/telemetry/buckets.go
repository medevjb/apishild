package main

// Bucket boundary set 1 (DOMAIN_MODEL §7.3, ADR-0017 §25). Shared constant with
// the backend (PHP); the test vector in buckets_test.go is the one both
// codebases must reproduce (TEL-17, TEL-18).

const (
	boundarySet = 1
	bucketCount = 25 // 24 upper bounds + the overflow bucket
)

// bucketUpperUS are the inclusive upper bounds in microseconds.
var bucketUpperUS = [bucketCount - 1]int64{
	250, 500, 1000, 2000, 3000, 5000, 7500, 10000, 15000, 20000, 30000, 50000,
	75000, 100000, 150000, 200000, 300000, 500000, 750000, 1000000, 2000000, 5000000, 10000000, 30000000,
}

// bucketIndex returns the smallest i with d <= upper[i], else 24 (overflow).
// Negative durations never occur (mapping clamps to 0) and land in bucket 0.
func bucketIndex(durationUS int64) int {
	for i, u := range bucketUpperUS {
		if durationUS <= u {
			return i
		}
	}
	return bucketCount - 1
}
