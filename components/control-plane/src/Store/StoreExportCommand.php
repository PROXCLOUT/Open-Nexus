<?php

declare(strict_types=1);

namespace App\Store;

use App\Entity\StoreItem;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Exports local store items as one-file bundles (`<id>-<version>.opennexus-store.json`) for `nexus:store:import` or the panel.
 * Only portable content: no visibility, prices, entitlements, secret defaults, installations or audit data.
 */
#[AsCommand(name: 'nexus:store:export', description: 'Export a local store item (or all) as a bundle file')]
final class StoreExportCommand extends Command
{
    public function __construct(private readonly LocalStore $local, private readonly StoreBundle $bundles, private readonly EntityManagerInterface $em, private readonly \App\Audit\Audit $audit)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('id', InputArgument::OPTIONAL, 'store item id (local.<name>)')
            ->addOption('release', null, InputOption::VALUE_REQUIRED, 'head (draft), published or a version number', 'head')
            ->addOption('out', null, InputOption::VALUE_REQUIRED, 'file, "-" for stdout, or (with --all) a directory', '-')
            ->addOption('all', null, InputOption::VALUE_NONE, 'export all local items into the directory given by --out');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $out = (string) $input->getOption('out');
        $which = (string) $input->getOption('release');
        if ($input->getOption('all')) {
            $out !== '-' || throw new \InvalidArgumentException('--all needs --out=<directory>');
            is_dir($out) || @mkdir($out, 0750, true) || throw new \RuntimeException("cannot create {$out}");
            $n = 0;
            foreach ($this->em->getRepository(StoreItem::class)->findBy([], ['id' => 'ASC']) as $item) {
                $bundle = $this->bundles->export($item, $which === 'published' && $item->getPublishedVersion() === null ? 'head' : $which);
                $this->write(rtrim($out, '/').'/'.StoreBundle::fileName($bundle), $bundle);
                $this->audit->recordIds('console', 'store.item.exported', $item->getId(), ['version' => $bundle['source']['version']]);
                ++$n;
            }
            $output->writeln(sprintf('%d Vorlage(n) exportiert nach %s', $n, $out));

            return Command::SUCCESS;
        }
        $id = $input->getArgument('id');
        if (!is_string($id)) {
            $output->writeln('<error>id or --all required</error>');

            return Command::FAILURE;
        }
        $bundle = $this->bundles->export($this->local->find($id), $which);
        $this->audit->recordIds('console', 'store.item.exported', $id, ['version' => $bundle['source']['version']]);
        if ($out === '-') {
            $output->write(self::encode($bundle), false, OutputInterface::OUTPUT_RAW);
        } else {
            $this->write(is_dir($out) ? rtrim($out, '/').'/'.StoreBundle::fileName($bundle) : $out, $bundle);
            $output->writeln(sprintf('%s exportiert nach %s', $id, $out));
        }

        return Command::SUCCESS;
    }

    /** @param array<string, mixed> $bundle */
    private function write(string $file, array $bundle): void
    {
        file_put_contents($file, self::encode($bundle)) !== false || throw new \RuntimeException("cannot write {$file}");
    }

    /** @param array<string, mixed> $bundle */
    public static function encode(array $bundle): string
    {
        return json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }
}
