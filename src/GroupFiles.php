<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage;

use Generator;
use Rasuvaeff\Yii3Filestorage\Repository\MaintenanceRepositoryInterface;

/**
 * Every file of one group, page by page, optionally only those whose metadata
 * carries a key.
 *
 * "Re-point the avatar group", "audit what the old policy accepted", "list
 * everything a tenant's gallery holds" all start from this iteration. The
 * repository filters by group; the metadata key is filtered here, so with one
 * the cost is every row of the group. Right for a backfill or an audit, wrong
 * for a request.
 *
 * @api
 */
final readonly class GroupFiles
{
    private const int PAGE = 500;

    /**
     * @param non-empty-string $groupName
     * @param non-empty-string|null $metadataKey When set, only files whose
     *        metadata carries this key are yielded — the dimensions decorator
     *        writes `width`/`height`, and "every image we know the size of"
     *        is a real backfill question.
     */
    public function __construct(
        private MaintenanceRepositoryInterface $repository,
        private string $groupName,
        private ?string $metadataKey = null,
    ) {}

    /**
     * @return Generator<int, File>
     */
    public function __invoke(): Generator
    {
        $after = null;
        while (true) {
            $page = [];
            foreach ($this->repository->files($after, self::PAGE, [$this->groupName]) as $file) {
                $page[] = $file;
            }

            if ($page === []) {
                return;
            }

            foreach ($page as $file) {
                $after = $file->id;

                if ($this->metadataKey !== null && !\array_key_exists($this->metadataKey, $file->metadata)) {
                    continue;
                }

                yield $file;
            }
        }
    }
}
