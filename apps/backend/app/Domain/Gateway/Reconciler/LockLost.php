<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Reconciler;

use RuntimeException;

/**
 * Fencing: the worker no longer owns `gateway:reconcile`; it must stop without writing.
 * Recovery (gateway:recover) finishes the deployment (contract §8.1).
 */
final class LockLost extends RuntimeException {}
