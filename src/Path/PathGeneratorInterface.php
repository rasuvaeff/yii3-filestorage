<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Path;

/**
 * Produces the relative path of a newly stored object.
 *
 * Implementations are collision-resistant and always produce a *new* logical
 * object: they never receive a content hash, so a plain write can never be
 * turned into silent sharing. Content-addressed keys are a separate contract,
 * {@see ContentAddressedKeyGeneratorInterface}, owned by the dedup path.
 *
 * The built-in generators emit `<…segments…>/<key>/original.<ext>` — a
 * directory per stored file, the shape of the default `DirectoryLayout`: a
 * derivative lives next to its original (`<key>/thumb.webp`) and deleting a
 * file is one directory operation. A generator has to fit the layout of the
 * store it writes to ({@see \Rasuvaeff\Yii3Filestorage\Store\Layout\LayoutCompatibility}
 * checks the pair), and what it returns is persisted in `File::$relativePath`:
 * a path already written stays where it is, whatever the generator does later.
 *
 * @api
 */
interface PathGeneratorInterface
{
    /**
     * @param non-empty-string $groupName
     * @param non-empty-string|null $mediaType The *detected* type, the only thing known about the
     *        content here. The upload is not passed: its name and declared type are the client's,
     *        and a path must not carry either.
     *
     * @return non-empty-string Relative path under the store root.
     */
    public function generate(string $groupName, ?string $mediaType): string;
}
