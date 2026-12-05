<?php

declare(strict_types=1);

namespace App\Domain\Gateway\Upstreams;

use App\Domain\Gateway\Destinations\DestinationReason;
use App\Domain\Gateway\Destinations\DestinationValidator;
use App\Http\Errors\ApiException;

/**
 * Write-time destination check of a target list (GATEWAY_CONTRACT §9): syntax errors are
 * 422 validation_failed field errors, every other failure is 422
 * destination_not_allowed with `details.targets[] = {index, reason}`.
 */
final class TargetDestinations
{
    public function __construct(private readonly DestinationValidator $validator) {}

    /**
     * @param  list<array{host: string, port: int, weight?: int}>  $targets
     */
    public function assertAllowed(array $targets): void
    {
        $syntax = [];
        $failures = [];

        foreach ($targets as $index => $target) {
            $reason = $this->validator->check($target['host'], $target['port']);

            if ($reason === DestinationReason::Syntax) {
                $syntax["targets.{$index}.host"] = [$reason->message()];
            } elseif ($reason !== null) {
                $failures[] = ['index' => $index, 'reason' => $reason->value, 'field' => $reason->field(), 'message' => $reason->message()];
            }
        }

        if ($syntax !== []) {
            throw new ApiException(422, 'validation_failed', 'The given data was invalid.', fields: $syntax);
        }

        if ($failures !== []) {
            throw ApiException::destinationNotAllowed($failures);
        }
    }
}
