<?php

declare(strict_types=1);

use App\Support\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseHostTest extends TestCase
{
    /** @param list<string> $answers */
    private static function targets(string $host, ?string $pinned, array $answers): array
    {
        return iterator_to_array(Database::mysqlTargets($host, $pinned, static fn (): array => $answers), false);
    }

    public function testTheNameIsResolvedOnEveryConnection(): void
    {
        // The pinned address of an older .env no longer wins over DNS.
        self::assertSame(['10.0.0.2'], self::targets('db.test', '10.0.0.1', ['10.0.0.2']));
        self::assertSame(['10.0.0.3'], self::targets('db.test', '10.0.0.1', ['10.0.0.3']));
        // It is the fallback while DNS does not answer.
        self::assertSame(['10.0.0.1'], self::targets('db.test', '10.0.0.1', []));
        self::assertSame(['127.0.0.1'], self::targets('localhost', '127.0.0.1', []));
        self::assertSame(['localhost'], self::targets('localhost', null, []));
        self::assertSame(['192.168.1.5'], self::targets('192.168.1.5', null, []));
    }

    public function testForbiddenAnswersAreSkippedOrRefused(): void
    {
        self::assertSame(['10.0.0.2'], self::targets('db.test', null, ['169.254.169.254', '10.0.0.2']));
        // A name that moved to a forbidden address is refused, pin or not.
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('forbidden');
        self::targets('db.test', '10.0.0.1', ['169.254.169.254']);
    }

    public function testAnUnresolvableNameIsNeverHandedToTheDriver(): void
    {
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('Cannot resolve');
        self::targets('db.test', '169.254.169.254', []);
    }

    public static function addresses(): array
    {
        return [
            ['169.254.169.254', true], ['169.254.0.1', true], ['100.100.100.200', true], ['fe80::1', true], ['FE80::1%en0', true],
            ['fd00:ec2::254', true], ['fd00:0ec2:0::0254', true], ['::ffff:169.254.169.254', true], ['::ffff:a9fe:a9fe', true],
            ['::169.254.169.254', true], ['64:ff9b::a9fe:a9fe', true], ['not-an-ip', true],
            ['127.0.0.1', false], ['::1', false], ['10.0.0.1', false], ['192.168.0.1', false], ['fd00::1', false], ['100.100.100.201', false], ['8.8.8.8', false],
        ];
    }

    #[DataProvider('addresses')]
    public function testForbiddenAddresses(string $address, bool $forbidden): void
    {
        self::assertSame($forbidden, Database::isForbiddenAddress($address));
    }
}
