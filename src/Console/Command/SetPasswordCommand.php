<?php

namespace App\Console\Command;

use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:set-password',
    description: 'Set or change the sign-in password (signs out every device)',
)]
final class SetPasswordCommand extends Command
{
    public const MIN_LENGTH = 10;

    public function __construct(private string $rootDir)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $asIs = static fn ($v) => (string) $v;
        $password = (string) $io->askHidden('New password (at least ' . self::MIN_LENGTH . ' characters)', $asIs);
        if (mb_strlen($password) < self::MIN_LENGTH) {
            $io->error('The password must have at least ' . self::MIN_LENGTH . ' characters. Nothing was changed.');
            return Command::FAILURE;
        }
        if ($password !== (string) $io->askHidden('Same password again', $asIs)) {
            $io->error('The two passwords are different. Nothing was changed.');
            return Command::FAILURE;
        }

        try {
            self::store($this->rootDir . '/.env.local', $password);
        } catch (RuntimeException $e) {
            $io->error($e->getMessage());
            return Command::FAILURE;
        }
        $io->success('Password saved in .env.local. Every device has to sign in again.');
        return Command::SUCCESS;
    }

    /** Replaces APP_PASSWORD_HASH in the env file and keeps every other line. */
    public static function store(string $file, string $password): void
    {
        $current = is_file($file) ? @file_get_contents($file) : '';
        if ($current === false) {
            throw new RuntimeException("Cannot read $file");
        }
        // Single quotes: the hash contains "$", which Dotenv would otherwise expand.
        $line = "APP_PASSWORD_HASH='" . password_hash($password, PASSWORD_DEFAULT) . "'";
        $kept = rtrim((string) preg_replace('/^APP_PASSWORD_HASH=.*(\R|$)/m', '', $current));
        if (@file_put_contents($file, ($kept === '' ? '' : $kept . "\n") . $line . "\n", LOCK_EX) === false) {
            throw new RuntimeException("Cannot write $file");
        }
    }
}
