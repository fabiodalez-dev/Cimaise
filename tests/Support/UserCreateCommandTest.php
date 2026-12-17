<?php

declare(strict_types=1);

use App\Support\Database;
use App\Tasks\UserCreateCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class UserCreateCommandTest extends TestCase
{
    public function testResetRevokesRememberMe(): void
    {
        $db = new Database(database: ':memory:', isSqlite: true);
        $db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sqlite.sql'));
        $command = new CommandTester(new UserCreateCommand($db));
        $command->execute(['email' => 'cli@user.test', 'password' => 'First-Pass-1']);
        $db->pdo()->exec("UPDATE users SET remember_token = 'abc', remember_token_expires_at = '2999-01-01 00:00:00'");

        $command->execute(['email' => 'cli@user.test', 'password' => 'Second-Pass-2', '--reset' => true]);
        $user = $db->query('SELECT password_hash, remember_token, remember_token_expires_at FROM users')->fetch();
        self::assertTrue(password_verify('Second-Pass-2', $user['password_hash']));
        self::assertNull($user['remember_token']);
        self::assertNull($user['remember_token_expires_at']);
    }
}
