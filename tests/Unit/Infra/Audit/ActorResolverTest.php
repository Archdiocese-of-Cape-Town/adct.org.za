<?php

declare(strict_types=1);

namespace ADCT\ParishIntake\Tests\Unit\Infra\Audit;

use ADCT\ParishIntake\Infra\Audit\ActorResolver;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActorResolverTest extends TestCase
{
    public function testTheActorIsTheSignedInUsersAddress(): void
    {
        self::assertSame('dean@example.test', (new ActorResolver(static fn (): ?string => 'dean@example.test'))->actor());
    }

    #[DataProvider('unattributable')]
    public function testNoSignedInAddressIsRecordedAsTheSystem(?string $email): void
    {
        self::assertSame(ActorResolver::SYSTEM_ACTOR, (new ActorResolver(static fn (): ?string => $email))->actor());
        self::assertSame('system', ActorResolver::SYSTEM_ACTOR);
    }

    /** @return array<string, array{0: ?string}> */
    public static function unattributable(): array
    {
        return ['no user' => [null], 'user without an address' => ['']];
    }

    public function testAnAddressThatIsNotAnEmailIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ActorResolver(static fn (): string => 'not an address'))->actor();
    }
}
