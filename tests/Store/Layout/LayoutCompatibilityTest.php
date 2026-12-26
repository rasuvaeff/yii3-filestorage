<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3Filestorage\Tests\Store\Layout;

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use Override;
use Rasuvaeff\Understudy\Arg;
use Rasuvaeff\Understudy\Invocation;
use Rasuvaeff\Understudy\Understudy;
use Rasuvaeff\Yii3Filestorage\Exception\InvalidConfigException;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Path\ContentAddressedKeyGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Path\FlatSha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Path\PathGeneratorInterface;
use Rasuvaeff\Yii3Filestorage\Path\RandomPathGenerator;
use Rasuvaeff\Yii3Filestorage\Path\Sha256KeyGenerator;
use Rasuvaeff\Yii3Filestorage\Store\DerivativeDescriptor;
use Rasuvaeff\Yii3Filestorage\Store\Layout\DirectoryLayout;
use Rasuvaeff\Yii3Filestorage\Store\Layout\FlatSiblingLayout;
use Rasuvaeff\Yii3Filestorage\Store\Layout\LayoutCompatibility;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectLayoutInterface;
use Rasuvaeff\Yii3Filestorage\Store\Layout\ObjectSet;
use Rasuvaeff\Yii3Filestorage\Store\StoredObjectId;
use Rasuvaeff\Yii3Filestorage\Test\InMemoryStore;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

use function Rasuvaeff\Understudy\when;

/**
 * Review 1.0 A1: the key generator and the layout are configured in two
 * places, and a mismatch deletes other files' bytes.
 */
#[Test]
#[Covers(LayoutCompatibility::class)]
final class LayoutCompatibilityTest
{
    #[DataProvider('soundContentPairProvider')]
    public function aSoundContentAddressedPairHasNoProblem(
        ContentAddressedKeyGeneratorInterface $keys,
        ObjectLayoutInterface $layout,
    ): void {
        Assert::null(LayoutCompatibility::contentKeysProblem($keys, $layout));
    }

    public static function soundContentPairProvider(): iterable
    {
        yield 'directory keys, directory layout' => [new Sha256KeyGenerator(), new DirectoryLayout()];
        yield 'directory keys, flat layout' => [new Sha256KeyGenerator(), new FlatSiblingLayout()];
        yield 'flat keys, flat layout' => [new FlatSha256KeyGenerator(), new FlatSiblingLayout()];
    }

    public function flatKeysUnderTheDirectoryLayoutAreAProblem(): void
    {
        $problem = LayoutCompatibility::contentKeysProblem(new FlatSha256KeyGenerator(), new DirectoryLayout());

        Assert::string((string) $problem)->contains(
            'Content-addressed key generator ' . FlatSha256KeyGenerator::class . ' and layout '
            . DirectoryLayout::class . ' cannot share a store: ',
        );
        Assert::string((string) $problem)->contains('needs FlatSiblingLayout');
    }

    /**
     * Over-reach in one direction is enough: deleting the first file takes
     * the second along, though deleting the second leaves the first alone.
     */
    public function aLayoutThatDeletesANeighbourOneWayOnlyIsAProblem(): void
    {
        $layout = new class implements ObjectLayoutInterface {
            #[Override]
            public function derivativePath(StoredObjectId $object, DerivativeDescriptor $derivative): string
            {
                return $object->relativePath . '-' . $derivative->fileName();
            }

            #[Override]
            public function ownerOf(StoredObjectId $object): string
            {
                return $object->relativePath;
            }

            #[Override]
            public function deletion(StoredObjectId $object): ObjectSet
            {
                return str_contains($object->relativePath, '/abcd0')
                    ? ObjectSet::tree(new StoredObjectId($object->directory()))
                    : ObjectSet::tree($object);
            }
        };

        $problem = LayoutCompatibility::contentKeysProblem(new FlatSha256KeyGenerator(), $layout);

        Assert::string((string) $problem)->contains('would also remove "probe/ab/cd/abcd1111');
    }

    /**
     * The probe does not depend on the layout refusing: a third-party layout
     * that deletes a flat key's directory is caught by what it would delete.
     */
    public function aLayoutThatWouldDeleteANeighbourIsAProblem(): void
    {
        $problem = LayoutCompatibility::contentKeysProblem(new FlatSha256KeyGenerator(), $this->bucketLayout());

        Assert::string((string) $problem)->contains('would also remove "probe/ab/cd/abcd1111');
    }

    /**
     * One digest under two extensions is two keys of a generator that puts the
     * extension into the path. A layout whose deletion takes both removes the
     * second blob with the first — what `FlatSiblingLayout` did until 0.10.1.
     */
    public function aLayoutThatTakesTheSameDigestUnderAnotherExtensionIsAProblem(): void
    {
        $keys = $this->directoryPerDigest();
        $layout = $this->bucketLayout();

        Assert::same(
            LayoutCompatibility::contentKeysProblem($keys, $layout),
            'Content-addressed key generator ' . $keys::class . ' and layout ' . $layout::class
            . ' cannot share a store: deleting "probe/abcd' . str_repeat('0', 60) . '/blob.jpg" would also remove "probe/abcd'
            . str_repeat('0', 60) . '/blob.bin", the same content stored under another extension',
        );
    }

    /**
     * The variant without an extension is probed even when the other one is
     * skipped: here every extension becomes `jpg`, so `bin` gives the same key.
     */
    public function theBareNameIsProbedWhenAnotherExtensionGivesTheSameKey(): void
    {
        $keys = Understudy::for(ContentAddressedKeyGeneratorInterface::class);
        when(static fn(): string => $keys->generate(Arg::any(), Arg::any(), Arg::any()))->answers(
            static fn(Invocation $call): string => $call->arg('scope') . '/' . $call->arg('sha256')
                . ($call->arg('extension') === null ? '/blob' : '/blob.jpg'),
        );

        Assert::string((string) LayoutCompatibility::contentKeysProblem($keys, $this->bucketLayout()))
            ->contains('/blob.jpg" would also remove "probe/abcd' . str_repeat('0', 60) . '/blob", the same content');
    }

    /**
     * And when the generator refuses the other extension outright.
     */
    public function theBareNameIsProbedWhenAnotherExtensionIsRefused(): void
    {
        $keys = Understudy::delegate(ContentAddressedKeyGeneratorInterface::class, $this->directoryPerDigest());
        when(static fn(): string => $keys->generate(Arg::any(), Arg::any(), 'bin'))
            ->throws(new InvalidArgumentException('no bin here'));

        Assert::string((string) LayoutCompatibility::contentKeysProblem($keys, $this->bucketLayout()))
            ->contains('/blob.jpg" would also remove "probe/abcd' . str_repeat('0', 60) . '/blob", the same content');
    }

    /**
     * One direction is enough: the other variant's set takes the `jpg`, the
     * set of the `jpg` is sound.
     */
    #[DataProvider('oneWayProvider')]
    public function aLayoutThatTakesTheOtherExtensionOneWayOnlyIsAProblem(bool $broadForJpg): void
    {
        $broad = $this->bucketLayout();
        $layout = Understudy::delegate(ObjectLayoutInterface::class, $broad);
        when(static fn(): string => $layout->derivativePath(Arg::any(), Arg::any()))->answers(
            static fn(Invocation $call): string => $call->arg('object')->relativePath . '/thumb.webp',
        );
        when(static fn(): ObjectSet => $layout->deletion(Arg::any()))->answers(
            static function (Invocation $call) use ($broad, $broadForJpg): ObjectSet {
                $object = $call->arg('object');
                \assert($object instanceof StoredObjectId);

                return str_ends_with($object->relativePath, '.jpg') === $broadForJpg
                    ? $broad->deletion($object)
                    : ObjectSet::tree($object);
            },
        );

        Assert::string((string) LayoutCompatibility::contentKeysProblem($this->directoryPerDigest(), $layout))
            ->contains('the same content stored under another extension');
    }

    public static function oneWayProvider(): iterable
    {
        yield 'the first takes the other' => [true];
        yield 'the other takes the first' => [false];
    }

    /**
     * A generator that ignores the extension gives one key for both: nothing
     * to compare, and no problem.
     */
    public function aGeneratorIgnoringTheExtensionIsNotProbedForIt(): void
    {
        Assert::null(LayoutCompatibility::contentKeysProblem(new Sha256KeyGenerator(), new DirectoryLayout()));
    }

    public function aLayoutGivingTwoFilesOneDerivativeIsAProblem(): void
    {
        $layout = new class implements ObjectLayoutInterface {
            #[Override]
            public function derivativePath(StoredObjectId $object, DerivativeDescriptor $derivative): string
            {
                return 'shared/' . $derivative->fileName();
            }

            #[Override]
            public function ownerOf(StoredObjectId $object): string
            {
                return $object->relativePath;
            }

            #[Override]
            public function deletion(StoredObjectId $object): ObjectSet
            {
                return ObjectSet::tree($object);
            }
        };

        $problem = LayoutCompatibility::contentKeysProblem(new FlatSha256KeyGenerator(), $layout);

        Assert::string((string) $problem)->contains(
            'get the same derivative path "shared/probe.webp", so one file\'s preview would be served for the other',
        );
    }

    public function aLayoutThatLeavesTheDerivativeBehindIsAProblem(): void
    {
        $layout = new class implements ObjectLayoutInterface {
            #[Override]
            public function derivativePath(StoredObjectId $object, DerivativeDescriptor $derivative): string
            {
                return 'previews/' . basename($object->relativePath) . '-' . $derivative->fileName();
            }

            #[Override]
            public function ownerOf(StoredObjectId $object): string
            {
                return $object->relativePath;
            }

            #[Override]
            public function deletion(StoredObjectId $object): ObjectSet
            {
                return ObjectSet::tree($object);
            }
        };

        $problem = LayoutCompatibility::contentKeysProblem(new FlatSha256KeyGenerator(), $layout);

        Assert::string((string) $problem)->contains('is not deleted with it, or is deleted with another file');
    }

    public function aLayoutThatDoesNotDeleteTheKeyItselfIsAProblem(): void
    {
        $layout = new class implements ObjectLayoutInterface {
            #[Override]
            public function derivativePath(StoredObjectId $object, DerivativeDescriptor $derivative): string
            {
                return $object->relativePath . '-' . $derivative->fileName();
            }

            #[Override]
            public function ownerOf(StoredObjectId $object): string
            {
                return $object->relativePath;
            }

            #[Override]
            public function deletion(StoredObjectId $object): ObjectSet
            {
                return ObjectSet::tree(new StoredObjectId('elsewhere/' . $object->relativePath));
            }
        };

        Assert::string((string) LayoutCompatibility::contentKeysProblem(new FlatSha256KeyGenerator(), $layout))
            ->contains('would not remove it');
    }

    public function aGeneratorIgnoringTheContentIsAProblem(): void
    {
        $keys = new class implements ContentAddressedKeyGeneratorInterface {
            #[Override]
            public function generate(string $scope, string $sha256, ?string $extension = null): string
            {
                return 'constant/original';
            }
        };

        Assert::string((string) LayoutCompatibility::contentKeysProblem($keys, new DirectoryLayout()))
            ->contains('returned "constant/original" for two different objects');
    }

    public function aGeneratorRefusingTheProbeIsAProblem(): void
    {
        $keys = new class implements ContentAddressedKeyGeneratorInterface {
            #[Override]
            public function generate(string $scope, string $sha256, ?string $extension = null): string
            {
                throw new \InvalidArgumentException('no');
            }
        };

        Assert::string((string) LayoutCompatibility::contentKeysProblem($keys, new DirectoryLayout()))
            ->contains('refused a probe digest: no');
    }

    public function theAssertionNamesTheStore(): void
    {
        Expect::exception(InvalidConfigException::class)->withMessageContaining('Store "blobs": Content-addressed key generator');

        LayoutCompatibility::assertContentKeys(
            new FlatSha256KeyGenerator(),
            new InMemoryStore('blobs', new Psr17Factory()),
        );
    }

    #[\Testo\Assert\ExpectNoAssertions]
    public function theAssertionPassesASoundPair(): void
    {
        LayoutCompatibility::assertContentKeys(
            new FlatSha256KeyGenerator(),
            new InMemoryStore('blobs', new Psr17Factory(), layout: new FlatSiblingLayout()),
        );
        LayoutCompatibility::assertPaths(
            new RandomPathGenerator(),
            new InMemoryStore('blobs', new Psr17Factory()),
        );
    }

    #[DataProvider('layoutProvider')]
    public function theRandomPathGeneratorFitsBothShippedLayouts(ObjectLayoutInterface $layout): void
    {
        Assert::null(LayoutCompatibility::pathsProblem(new RandomPathGenerator(), $layout));
    }

    public static function layoutProvider(): iterable
    {
        yield 'directory' => [new DirectoryLayout()];
        yield 'flat' => [new FlatSiblingLayout()];
    }

    public function aPathGeneratorEmittingBareNamesUnderTheDirectoryLayoutIsAProblem(): void
    {
        $paths = new class implements PathGeneratorInterface {
            #[Override]
            public function generate(string $groupName, ?string $mediaType): string
            {
                return $groupName . '/' . bin2hex(random_bytes(8)) . '.jpg';
            }
        };

        Expect::exception(InvalidConfigException::class)->withMessageContaining('Store "memory": Path generator');

        LayoutCompatibility::assertPaths($paths, new InMemoryStore('memory', new Psr17Factory()));
    }

    public function aPathGeneratorRefusingTheProbeIsAProblem(): void
    {
        $paths = new class implements PathGeneratorInterface {
            #[Override]
            public function generate(string $groupName, ?string $mediaType): string
            {
                throw new \InvalidArgumentException('no');
            }
        };

        Assert::string((string) LayoutCompatibility::pathsProblem($paths, new DirectoryLayout()))
            ->contains('Path generator ' . $paths::class . ' refused a probe: no');
    }

    /**
     * Review 1.0 pass 2 (maintenance), N8: two random paths almost never
     * share a fan-out bucket, so a third-party "delete the directory" layout
     * with flat random paths passed the probe 255 times in 256. The probe now
     * looks for a pair that shares a directory among many generated paths.
     */
    public function flatRandomPathsUnderALayoutThatDeletesTheDirectoryAreAProblem(): void
    {
        $paths = new class implements PathGeneratorInterface {
            #[Override]
            public function generate(string $groupName, ?string $mediaType): string
            {
                return $groupName . '/' . bin2hex(random_bytes(1)) . '/' . bin2hex(random_bytes(16)) . '.jpg';
            }
        };

        for ($attempt = 0; $attempt < 20; ++$attempt) {
            Assert::string((string) LayoutCompatibility::pathsProblem($paths, $this->bucketLayout()))
                ->contains('another file\'s bytes');
        }
    }

    /**
     * Paths that never share a directory are probed as a plain pair: a key
     * directory per file is the default, and sound.
     */
    public function pathsThatNeverShareADirectoryAreStillProbed(): void
    {
        Assert::null(LayoutCompatibility::pathsProblem(new RandomPathGenerator(), new DirectoryLayout()));
        Assert::null(LayoutCompatibility::pathsProblem(new RandomPathGenerator(), $this->bucketLayout()));
    }

    /**
     * A key directory per digest, with the extension in the file's name.
     */
    private function directoryPerDigest(): ContentAddressedKeyGeneratorInterface
    {
        return new class implements ContentAddressedKeyGeneratorInterface {
            #[Override]
            public function generate(string $scope, string $sha256, ?string $extension = null): string
            {
                return $scope . '/' . $sha256 . '/blob' . ($extension === null ? '' : '.' . $extension);
            }
        };
    }

    private function bucketLayout(): ObjectLayoutInterface
    {
        return new class implements ObjectLayoutInterface {
            #[Override]
            public function derivativePath(StoredObjectId $object, DerivativeDescriptor $derivative): string
            {
                return $object->directory() . '/' . $derivative->fileName();
            }

            #[Override]
            public function ownerOf(StoredObjectId $object): string
            {
                return $object->directory();
            }

            #[Override]
            public function deletion(StoredObjectId $object): ObjectSet
            {
                return ObjectSet::tree(new StoredObjectId($object->directory()));
            }
        };
    }

    // ---- tenant in the key (follow-up to -db wave 2) ---------------------------

    #[DataProvider('tenantKeepingGeneratorProvider')]
    public function aGeneratorThatKeepsTheScopeHasNoTenantProblem(ContentAddressedKeyGeneratorInterface $keys): void
    {
        Assert::null(LayoutCompatibility::tenantProblem($keys));
        LayoutCompatibility::assertTenantKept($keys);
    }

    public static function tenantKeepingGeneratorProvider(): iterable
    {
        yield 'directory keys' => [new Sha256KeyGenerator()];
        yield 'flat keys without a prefix' => [new FlatSha256KeyGenerator()];
    }

    public function aPrefixedFlatGeneratorIgnoresTheTenant(): void
    {
        $problem = (string) LayoutCompatibility::tenantProblem(new FlatSha256KeyGenerator(prefix: 'blobs'));

        Assert::string($problem)->contains('Content-addressed key generator ' . FlatSha256KeyGenerator::class . ' ignores the tenant');
        Assert::string($problem)->contains('"tenant-a" and "tenant-b" both get "blobs/ab/cd/abcd');
    }

    /**
     * `-db` probes with its own scope keys (`sha/<tenant>/<group>`), so the
     * scopes are parameters and appear in the message.
     */
    public function theProbeScopesAreTheCallers(): void
    {
        $problem = (string) LayoutCompatibility::tenantProblem(
            new FlatSha256KeyGenerator(prefix: 'blobs'),
            'sha/aaaa/avatars',
            'sha/bbbb/avatars',
        );

        Assert::string($problem)->contains('"sha/aaaa/avatars" and "sha/bbbb/avatars" both get');
        Assert::null(LayoutCompatibility::tenantProblem(new Sha256KeyGenerator(), 'sha/aaaa/avatars', 'sha/bbbb/avatars'));
    }

    public function aGeneratorRefusingTheProbeScopeIsAProblem(): void
    {
        $problem = (string) LayoutCompatibility::tenantProblem(new Sha256KeyGenerator(), 'tenant a', 'tenant-b');

        Assert::string($problem)->contains(Sha256KeyGenerator::class . ' refused a probe scope');
        Assert::string($problem)->contains('Invalid content-addressed scope "tenant a"');
    }

    public function theSameScopeTwiceProvesNothingAndIsRefused(): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('The two probe scopes must differ');

        LayoutCompatibility::tenantProblem(new Sha256KeyGenerator(), 'tenant-a', 'tenant-a');
    }

    public function assertingATenantlessGeneratorThrows(): void
    {
        Expect::exception(InvalidConfigException::class);

        LayoutCompatibility::assertTenantKept(new FlatSha256KeyGenerator(prefix: 'blobs'));
    }
}
