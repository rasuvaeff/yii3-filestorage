<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Repository;

use Rasuvaeff\Yii3Filestorage\File;

/**
 * A repository that reads several rows at once.
 *
 * A list page that shows twenty files would otherwise ask twenty times. Not
 * part of {@see RepositoryInterface}: a caller checks for it and falls back to
 * `find()`.
 *
 * @api
 */
interface BatchRepositoryInterface extends RepositoryInterface
{
    /**
     * The files among these ids that exist and are visible, in no particular
     * order. An id that is not there is absent from the answer, exactly as
     * `find()` would answer null.
     *
     * @param list<string> $ids
     *
     * @return list<File>
     */
    public function findMany(array $ids): array;
}
