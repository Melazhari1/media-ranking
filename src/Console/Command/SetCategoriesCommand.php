<?php

namespace App\Console\Command;

use App\Console\Batch\CsvReport;
use App\Domain\MediaStatus;
use App\Import\Parsers;
use App\Services;
use PDO;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

#[AsCommand(
    name: 'app:set-categories',
    description: 'Set the type of many titles from a CSV with the columns id, title, category (reversible)',
)]
final class SetCategoriesCommand extends Command
{
    public function __construct(private Services $services)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'CSV file with the columns id, title, category')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show the changes, write nothing')
            ->setHelp(<<<'HELP'
A row is skipped when its id does not exist or its title is different, so a file made from one database
can't change the wrong titles in another. The status wording follows the type (Watch / Read).

The old values are saved in var/reports/categories-before-*.csv. To undo, run this command with that file.
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');
        $file = (string) $input->getArgument('file');
        if (!is_file($file) || !is_readable($file)) {
            $io->error("Cannot read $file");
            return Command::FAILURE;
        }
        $rows = Parsers::csvRows((string) file_get_contents($file));
        if (!$rows || array_diff(['id', 'title', 'category'], array_keys($rows[0]))) {
            $io->error('The file needs a header row with the columns id, title, category.');
            return Command::FAILURE;
        }

        $pdo = $this->services->pdo();
        $lookups = $this->services->lookups();
        $find = $pdo->prepare('SELECT m.id, m.title, m.status, m.category_id, c.name AS category FROM media m LEFT JOIN categories c ON c.id = m.category_id WHERE m.id = ?');
        $plan = [];
        $skipped = [];
        foreach ($rows as $row) {
            $find->execute([(int) $row['id']]);
            $media = $find->fetch(PDO::FETCH_ASSOC);
            $categoryId = $lookups->categoryId($row['category'], false);
            $reason = match (true) {
                !$media                                        => 'id not found',
                trim($media['title']) !== trim($row['title'])  => 'title is different: ' . $media['title'],
                $row['category'] !== '' && $categoryId === null => "unknown type '{$row['category']}'",
                default                                        => null,
            };
            if ($reason) {
                $skipped[] = [$row['id'], $row['title'], $reason];
                continue;
            }
            // A "status" column (present in the backup files) restores the exact old value.
            $status = array_key_exists('status', $row)
                ? MediaStatus::fromInput($row['status'])?->value
                : (MediaStatus::tryFrom((string) $media['status'])?->forCategory($row['category'])->value ?? $media['status']);
            if ((int) $media['category_id'] !== (int) $categoryId || (string) $status !== (string) $media['status']) {
                $plan[] = ['media' => $media, 'category_id' => $categoryId, 'category' => $row['category'], 'status' => $status];
            }
        }

        $io->table(['id', 'title', 'from', 'to', 'status'], array_map(
            fn ($p) => [$p['media']['id'], $p['media']['title'], $p['media']['category'] ?? '(none)', $p['category'] ?: '(none)', $p['status']],
            $plan
        ));
        if ($skipped) {
            $io->warning(count($skipped) . ' rows skipped');
            $io->table(['id', 'title', 'reason'], $skipped);
        }
        if ($dryRun || !$plan) {
            $io->success(count($plan) . ' titles would change. Nothing was written.');
            return Command::SUCCESS;
        }

        $backup = new CsvReport($this->services->varDir(), 'categories-before', ['id', 'title', 'category', 'status']);
        foreach ($plan as $p) {
            $backup->add([$p['media']['id'], $p['media']['title'], $p['media']['category'], $p['media']['status']]);
        }
        $backup->close();

        $update = $pdo->prepare('UPDATE media SET category_id = ?, status = ? WHERE id = ?');
        $pdo->beginTransaction();
        try {
            foreach ($plan as $p) {
                $update->execute([$p['category_id'], $p['status'], $p['media']['id']]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        $this->services->invalidateAggregates();
        $io->success(count($plan) . ' titles changed. Old values: ' . $backup->path);
        return Command::SUCCESS;
    }
}
