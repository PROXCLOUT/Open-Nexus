<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\Body;
use App\Audit\Audit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Updates the head (draft) of an existing local store item from a folder with store-item.json and the four scripts – the same
 * content `seed.sh` sends to `PATCH /system/store/items/{id}`, for the server console (no operator login with a second factor
 * needed). Nothing is published: test run and publishing stay with the human in the panel. Audited as `store.item.updated`.
 */
#[AsCommand(name: 'nexus:store:import', description: 'Update the draft of a local store item from a folder (store-item.json + scripts)')]
final class StoreImportCommand extends Command
{
    public function __construct(private readonly LocalStore $local, private readonly EntityManagerInterface $em, private readonly Audit $audit)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'folder with store-item.json, install.sh, update.sh, uninstall.sh, healthcheck.sh')
            ->addArgument('id', InputArgument::OPTIONAL, 'store item id', 'local.kiwi')
            ->addOption('repo-url', null, InputOption::VALUE_REQUIRED, 'https repository url (no credentials)')
            ->addOption('repo-ref', null, InputOption::VALUE_REQUIRED, 'tag or branch', 'main');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        $data = json_decode((string) @file_get_contents($dir.'/store-item.json'), true);
        if (!is_array($data)) {
            $output->writeln('<error>store-item.json missing or invalid</error>');

            return Command::FAILURE;
        }
        $url = $input->getOption('repo-url');
        $ref = (string) $input->getOption('repo-ref');
        if (is_string($url)) {
            preg_match('#^https://[^@\s]+$#', $url) === 1 || throw new \InvalidArgumentException('--repo-url: https without credentials');
            $data['source']['git'] = ['url' => $url, 'ref' => $ref];
            foreach ($data['inputs'] ?? [] as $i => $in) {
                ($in['key'] ?? null) === 'REPO_URL' && $data['inputs'][$i]['default'] = $url;
                ($in['key'] ?? null) === 'REPO_REF' && $data['inputs'][$i]['default'] = $ref;
            }
        }
        foreach (['install', 'update', 'uninstall', 'healthcheck'] as $phase) {
            $f = $dir.'/'.$phase.'.sh';
            is_file($f) && $data['scripts'][$phase] = (string) file_get_contents($f);
        }
        unset($data['slug']);

        $item = $this->local->find((string) $input->getArgument('id'));
        $body = Body::of($data);
        $changes = $this->local->parseContent($body);
        $kind = $this->local->parseKind($body, $item->getKind());
        $this->local->assertKindWithContent($kind, LocalStore::merge($this->local->head($item)->getContent(), $changes));
        $created = $this->local->applyContent($item, $changes, null, false, null, 'console');
        $this->em->flush();
        $this->audit->recordIds('console', 'store.item.updated', $item->getId(), ['fields' => 'import', 'version' => $item->getHeadVersion(), 'version_created' => $created ? 'true' : 'false']);
        $output->writeln(sprintf('%s: head %s (%s)', $item->getId(), $item->getHeadVersion(), $created ? 'neue Version' : 'Entwurf aktualisiert'));

        return Command::SUCCESS;
    }
}
