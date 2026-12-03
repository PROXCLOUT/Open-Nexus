<?php

declare(strict_types=1);

namespace App\Store;

use App\Api\Body;
use App\Audit\Audit;
use App\Entity\StoreItem;
use App\Entity\StoreItemVersion;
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
#[AsCommand(name: 'nexus:store:import', description: 'Update the draft of a local store item from a folder (store-item.json + scripts) or an exported bundle file')]
final class StoreImportCommand extends Command
{
    public function __construct(private readonly LocalStore $local, private readonly EntityManagerInterface $em, private readonly Audit $audit, private readonly StoreBundle $bundles)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('dir', InputArgument::REQUIRED, 'folder with store-item.json, install.sh, update.sh, uninstall.sh, healthcheck.sh, or a *.opennexus-store.json bundle file (see nexus:store:export)')
            ->addArgument('id', InputArgument::OPTIONAL, 'store item id (folder: default local.kiwi; bundle: default the id inside the bundle)')
            ->addOption('as', null, InputOption::VALUE_REQUIRED, 'bundle only: import as a NEW item with this id (local.<name> or <name>)')
            ->addOption('repo-url', null, InputOption::VALUE_REQUIRED, 'https repository url (no credentials)')
            ->addOption('repo-ref', null, InputOption::VALUE_REQUIRED, 'tag or branch', 'main')
            ->addOption('create', null, InputOption::VALUE_NONE, 'create the item as a draft when it does not exist yet (visibility from store-item.json, default operators only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = rtrim((string) $input->getArgument('dir'), '/');
        if (is_file($dir)) {
            return $this->importBundle($dir, $input, $output);
        }
        $input->getOption('as') === null || throw new \InvalidArgumentException('--as only works with a bundle file');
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
        $id = (string) ($input->getArgument('id') ?? 'local.kiwi');
        if ($input->getOption('create') && $this->local->entity($id) === null) {
            return $this->create($id, $data, $output);
        }
        unset($data['slug']);

        $item = $this->local->find($id);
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

    /**
     * A new draft (version 1.0.0) from store-item.json, with the same checks as `POST /system/store/items`. The id must be `local.<slug>`.
     *
     * @param array<string, mixed> $data
     */
    private function create(string $id, array $data, OutputInterface $output): int
    {
        $slug = (string) ($data['slug'] ?? '');
        preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/', $slug) === 1 && $id === 'local.'.$slug || throw new \InvalidArgumentException("store-item.json: slug must match the id {$id}");
        Store::find($id) === null || throw new \InvalidArgumentException("{$id} is a built-in item");
        $icon = $data['icon'] ?? null;
        $icon === null || is_string($icon) && preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $icon) === 1 || throw new \InvalidArgumentException('icon: name of a Lucide icon');
        $category = (string) ($data['category'] ?? 'other');
        in_array($category, LocalStore::CATEGORIES, true) || throw new \InvalidArgumentException('category: '.implode(', ', LocalStore::CATEGORIES));
        $body = Body::of($data);
        $content = LocalStore::merge(LocalStore::defaults(), $this->local->parseContent($body));
        $kind = $this->local->parseKind($body);
        $this->local->assertKindWithContent($kind, $content);
        $this->local->assertValid($content);
        $item = new StoreItem($slug, $body->string('name', 1, 80), $body->optionalString('description', 0, 8000), $icon, $category,
            $body->has('visibility') ? $this->local->parseVisibility($body) : ['mode' => 'operators', 'planIds' => []], '1.0.0', 'console', $kind);
        $this->em->persist($item);
        $this->em->persist(new StoreItemVersion($item->getId(), '1.0.0', $content, $body->optionalString('changelog', 0, 2000), 'console'));
        $this->em->flush();
        $this->audit->recordIds('console', 'store.item.created', $item->getId(), ['name' => $item->getName(), 'version' => '1.0.0']);
        $output->writeln(sprintf('%s: angelegt (Entwurf 1.0.0, nicht veröffentlicht)', $item->getId()));

        return Command::SUCCESS;
    }

    /** A bundle file: always lands in a draft, never publishes. Same checks as the API (`POST /system/store/items/import`). */
    private function importBundle(string $file, InputInterface $input, OutputInterface $output): int
    {
        filesize($file) <= StoreBundle::MAX_BYTES || throw new \InvalidArgumentException('bundle is larger than 2 MB');
        $bundle = $this->bundles->decode((string) file_get_contents($file));
        $as = $input->getOption('as');
        $given = $input->getArgument('id');
        $id = is_string($as) ? $this->bundles->targetId($as) : (is_string($given) ? $this->bundles->targetId($given) : $bundle['source']['id']);
        $mode = is_string($as) ? 'new' : ($this->local->entity($id) !== null ? 'update' : ($input->getOption('create') ? 'new' : null));
        if ($mode === null) {
            $output->writeln(sprintf('<error>%s does not exist: use --create or --as <new-id></error>', $id));

            return Command::FAILURE;
        }
        $result = $this->bundles->import($bundle, $mode, $id === $bundle['source']['id'] ? null : $id, 'console');
        $item = $result['item'];
        $output->writeln(sprintf('%s: %s (Entwurf %s, nicht veröffentlicht)', $item->getId(), $result['created'] ? 'angelegt' : 'Entwurf aktualisiert', $item->getHeadVersion()));

        return Command::SUCCESS;
    }
}
