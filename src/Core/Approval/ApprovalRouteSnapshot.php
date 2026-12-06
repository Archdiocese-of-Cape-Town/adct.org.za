<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Core\Approval;

use InvalidArgumentException;

/** A parish's deanery and every approver assignment on it, inactive ones included. */
final readonly class ApprovalRouteSnapshot
{
    /** @var list<Approver> */
    public array $approvers;

    /** @param list<Approver> $approvers */
    public function __construct(public ?int $deaneryId, public bool $deaneryActive, array $approvers)
    {
        if ($deaneryId !== null && $deaneryId < 1) {
            throw new InvalidArgumentException('A deanery ID must be positive when set.');
        }
        foreach ($approvers as $approver) {
            if (! $approver instanceof Approver) {
                throw new InvalidArgumentException('An approval route snapshot requires approver records.');
            }
        }
        $this->approvers = array_values($approvers);
    }
}
