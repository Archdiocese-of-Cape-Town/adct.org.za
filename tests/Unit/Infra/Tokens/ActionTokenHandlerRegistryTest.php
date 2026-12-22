<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Tokens;

use ADCT\ParishIntake\Infra\Tokens\ActionTokenActionHandlerInterface;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenBinding;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenHandlerRegistry;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenOutcome;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPreview;
use ADCT\ParishIntake\Infra\Tokens\ActionTokenPurpose;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ActionTokenHandlerRegistryTest extends TestCase
{
    public function testHandlersAreResolvedByPurposeWithoutProvidingBusinessActions(): void
    {
        $handler = new RegistryTestActionTokenHandler(ActionTokenPurpose::CONFIRM);
        $registry = new ActionTokenHandlerRegistry([$handler]);

        self::assertSame($handler, $registry->forPurpose(ActionTokenPurpose::CONFIRM));
        self::assertNull($registry->forPurpose(ActionTokenPurpose::APPROVE_EVENT));
    }

    public function testOnlyOneHandlerCanBeRegisteredForEachPurpose(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only one action token handler');

        new ActionTokenHandlerRegistry([
            new RegistryTestActionTokenHandler(ActionTokenPurpose::CONFIRM),
            new RegistryTestActionTokenHandler(ActionTokenPurpose::CONFIRM),
        ]);
    }
}

final class RegistryTestActionTokenHandler implements ActionTokenActionHandlerInterface
{
    public function __construct(private ActionTokenPurpose $actionPurpose)
    {
    }

    public function purpose(): ActionTokenPurpose
    {
        return $this->actionPurpose;
    }

    public function preview(ActionTokenBinding $binding): ?ActionTokenPreview
    {
        return new ActionTokenPreview('Preview', 'Summary', 'Continue');
    }

    public function perform(ActionTokenBinding $binding): ActionTokenOutcome
    {
        return new ActionTokenOutcome('Action completed.');
    }
}
