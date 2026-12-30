<?php

namespace Joomla\Plugin\System\RadicalForm\Helper;

use Joomla\Database\DatabaseInterface;
use Joomla\Filesystem\Exception\FilesystemException;
use Joomla\Filesystem\File;

\defined('_JEXEC') or die;

final class UploadStorage
{
    public const GROUP_PATTERN = UploadState::GROUP_PATTERN;

    private const MAINTENANCE_INTERVAL = 900;
    private const MAX_FILES = 10000;
    private const MAX_DIRECTORIES = 20000;
    private const FREE_SPACE_RESERVE = 16777216;

    private readonly string $root;
    private ?array $usage = null;

    private function __construct(private readonly UploadState $state)
    {
        $this->root = $state->root;
    }

    public static function open(string $path, DatabaseInterface $db): ?self
    {
        $state = UploadState::open($path, $db);

        return $state !== null ? new self($state) : null;
    }

    public static function isSegment(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9._-]*\z/', $name) === 1 && !str_ends_with($name, '.');
    }

    public function groupPath(string $group): ?string
    {
        if (!preg_match('/\A' . self::GROUP_PATTERN . '\z/', $group))
        {
            return null;
        }

        $name = 'rf-' . $group;
        $path = $this->join($this->root, $name);

        return !is_link($path) && !file_exists($path) ? $path : $this->directory([$name]);
    }

    public function directory(array $segments, bool $create = false): ?string
    {
        $directory = $this->root;

        foreach ($segments as $segment)
        {
            if (!self::isSegment($segment))
            {
                return null;
            }

            $candidate = $this->join($directory, $segment);

            if ($create && !is_link($candidate) && !file_exists($candidate))
            {
                // Another request may create this directory first. Check the resulting path either way.
                @mkdir($candidate);
            }

            $resolved = $this->resolveChild($directory, $candidate);

            if ($resolved === null || !is_dir($resolved))
            {
                return null;
            }

            $directory = $resolved;
        }

        return $directory;
    }

    public function file(string $directory, string $name, bool $allowNew = false): ?string
    {
        if (!self::isSegment($name) || !str_starts_with($directory, $this->join($this->root, ''))
            || realpath($directory) !== $directory)
        {
            return null;
        }

        $candidate = $this->join($directory, $name);

        if (is_link($candidate))
        {
            return null;
        }

        if ($allowNew && !file_exists($candidate))
        {
            return $candidate;
        }

        $resolved = $this->resolveChild($directory, $candidate);

        return $resolved !== null && is_file($resolved) ? $resolved : null;
    }

    public function admitUpload(string $client, int $fileCount): bool
    {
        if ($fileCount < 1 || $fileCount > UploadState::UPLOADS_PER_CLIENT_PER_MINUTE)
        {
            return false;
        }

        return $this->state->withLock(function () use ($client, $fileCount): bool
        {
            $now = time();
            $state = $this->state->read();
            $minute = intdiv($now, 60);
            if ($state['minute'] !== $minute)
            {
                $state['minute'] = $minute;
                $state['attempts'] = 0;
                $state['clients'] = [];
            }

            $clientAttempts = ($state['clients'][$client] ?? 0) + $fileCount;
            $attempts = $state['attempts'] + $fileCount;
            if ($attempts > UploadState::UPLOADS_PER_STORAGE_PER_MINUTE || $clientAttempts > UploadState::UPLOADS_PER_CLIENT_PER_MINUTE)
            {
                return false;
            }

            $state['attempts'] = $attempts;
            $state['clients'][$client] = $clientAttempts;

            $this->state->write($state);

            return true;
        });
    }

    /** Publish validated files with exclusive access to quota accounting. */
    public function uploadBatch(string $group, int $retentionSeconds, callable $upload): array
    {
        return $this->state->withLock(function () use ($group, $retentionSeconds, $upload): array
        {
            $now = time();
            $state = $this->state->read();
            $this->recoverUntrackedMutations($state);
            $this->settleCompletedMutations($state);
            if (isset($state['mutations'][$group]))
            {
                $this->refreshGroupUsage($state, $group);
            }
            $usage = $this->beginQuotaChange($state);

            if ($usage === null || $state['checked'] > $now || $now - $state['checked'] >= self::MAINTENANCE_INTERVAL)
            {
                $temporaryUpload = $this->state->maintenancePath(UploadState::TEMP_UPLOAD_FILE);
                if (is_file($temporaryUpload) && !@unlink($temporaryUpload))
                {
                    throw new \RuntimeException('Cannot remove an interrupted RadicalForm upload.');
                }
                $this->cleanExpired($now - $retentionSeconds, $state['mutations']);
                $state['checked'] = $now;
                $usage = UploadState::EMPTY_USAGE;
                $this->measureDirectory($this->root, $usage, $state['mutations']);
            }

            $this->checkRecountRequired();
            $this->usage = $usage;
            try
            {
                $result = $upload();
                $state['usage'] = $this->usage;
                $this->applyGroupOperation($state, $group, $usage);
                $this->state->write($state);

                return $result;
            }
            finally
            {
                $this->usage = null;
            }
        });
    }

    /**
     * Keep quota accounting consistent while a legacy callback or layout can write to its group.
     *
     * The caller must run the returned closure in a finally block. A pending group's
     * baseline is the portion of the cached total already charged to that group.
     */
    public function beginGroupMutation(string $group): \Closure
    {
        if (!preg_match('/\A' . self::GROUP_PATTERN . '\z/', $group))
        {
            throw new \InvalidArgumentException('Invalid RadicalForm upload group.');
        }

        $lockName = $this->groupMutationLock($group);
        $handle = $this->state->acquireLock($lockName, LOCK_SH);
        try
        {
            $this->state->withLock(function () use ($group): void
            {
                $state = $this->state->read();
                if (!isset($state['mutations'][$group]))
                {
                    if (count($state['mutations']) >= UploadState::MAX_TRACKED_MUTATIONS)
                    {
                        throw new \RuntimeException('Too many concurrent RadicalForm upload writers.');
                    }
                    $state['mutations'][$group] = $this->measureGroup($group);
                    $this->state->write($state);
                }
            });
        }
        catch (\Throwable $error)
        {
            fclose($handle);
            throw $error;
        }

        return function () use ($handle, $group, $lockName): void
        {
            try
            {
                $this->state->withLock(function () use ($handle, $group, $lockName): void
                {
                    $state = $this->state->read();
                    fclose($handle);
                    if (isset($state['mutations'][$group]) && !$this->hasActiveMutations($lockName))
                    {
                        $this->refreshGroupUsage($state, $group);
                        unset($state['mutations'][$group]);
                        $this->state->write($state);
                    }
                });
            }
            finally
            {
                if (is_resource($handle))
                {
                    fclose($handle);
                }
            }
        };
    }

    /** Arrange a fresh count after a callback that cannot register its group. */
    public function beginUntrackedMutation(): \Closure
    {
        $handle = $this->state->acquireLock(UploadState::MUTATION_LOCK_FILE, LOCK_SH);
        try
        {
            if (!@touch($this->state->maintenancePath(UploadState::RECOUNT_FILE)))
            {
                throw new \RuntimeException('Cannot mark the RadicalForm quota for reconciliation.');
            }
        }
        catch (\Throwable $error)
        {
            fclose($handle);
            throw $error;
        }

        return static function () use ($handle): void {
            fclose($handle);
        };
    }

    private function recoverUntrackedMutations(array &$state): void
    {
        $path = $this->state->maintenancePath(UploadState::RECOUNT_FILE);
        if (!is_file($path))
        {
            return;
        }

        $lock = $this->state->openLockFile(UploadState::MUTATION_LOCK_FILE);
        try
        {
            if (!flock($lock, LOCK_EX | LOCK_NB))
            {
                throw new \RuntimeException('A RadicalForm upload writer is still active.');
            }

            // Commit the invalidation before removing the marker, including after a crash.
            $state['usage'] = null;
            $this->state->write($state);
            if (!@unlink($path))
            {
                throw new \RuntimeException('Cannot clear the RadicalForm quota reconciliation marker.');
            }
        }
        finally
        {
            fclose($lock);
        }
    }

    private function checkRecountRequired(): void
    {
        // A callback may have started while a slow sweep held the quota lock.
        if (is_file($this->state->maintenancePath(UploadState::RECOUNT_FILE)))
        {
            throw new \RuntimeException('RadicalForm upload changes require a fresh count.');
        }
    }

    private function beginQuotaChange(array &$state): ?array
    {
        $usage = $state['usage'];
        $state['usage'] = null;
        $this->state->write($state);

        return $usage;
    }

    private function settleCompletedMutations(array &$state): void
    {
        foreach (array_keys($state['mutations']) as $group)
        {
            if (!$this->hasActiveMutations($this->groupMutationLock($group)))
            {
                $this->refreshGroupUsage($state, $group);
                unset($state['mutations'][$group]);
            }
        }
    }

    private function refreshGroupUsage(array &$state, string $group): void
    {
        if ($state['usage'] === null)
        {
            return;
        }

        $before = $state['mutations'][$group];
        $after = $this->measureGroup($group);
        foreach ($before as $key => $count)
        {
            if ($state['usage'][$key] < $count)
            {
                $state['usage'] = null;
                break;
            }
            $state['usage'][$key] += $after[$key] - $count;
        }
        $state['mutations'][$group] = $after;
    }

    private function applyGroupOperation(array &$state, string $group, array $before): void
    {
        if (!isset($state['mutations'][$group]))
        {
            return;
        }

        $baseline = $state['mutations'][$group];
        foreach ($baseline as $key => $count)
        {
            $adjusted = $count + $state['usage'][$key] - $before[$key];
            if ($adjusted < 0)
            {
                $state['usage'] = null;
                return;
            }
            $baseline[$key] = $adjusted;
        }
        $state['mutations'][$group] = $baseline;
    }

    /** Return false on a write error, null when a quota would be exceeded. */
    public function store(string $group, string $field, string $name, string $source, int $size, int|float $maxBytes): ?bool
    {
        if ($this->usage === null || !self::isSegment($field) || !self::isSegment($name))
        {
            return false;
        }

        $groupName = 'rf-' . $group;
        $groupDirectory = $this->directory([$groupName]);
        $directory = $groupDirectory !== null ? $this->directory([$groupName, $field]) : null;
        $destination = $directory !== null ? $this->file($directory, $name, true) : null;
        if ($directory !== null && $destination === null)
        {
            return false;
        }

        $previousSize = $destination !== null && is_file($destination) ? $this->fileSize($destination) : null;
        $newDirectories = (int) ($groupDirectory === null) + (int) ($directory === null);
        if ($previousSize !== null && ($this->usage['files'] === 0 || $this->usage['bytes'] < $previousSize))
        {
            throw new \RuntimeException('RadicalForm upload state is out of date.');
        }

        $freeSpace = @disk_free_space($this->root);
        if ($this->usage['bytes'] - ($previousSize ?? 0) + $size >= $maxBytes
            || $this->usage['files'] + (int) ($previousSize === null) > self::MAX_FILES
            || $this->usage['directories'] + $newDirectories > self::MAX_DIRECTORIES
            || $freeSpace === false || $size + self::FREE_SPACE_RESERVE > $freeSpace)
        {
            return null;
        }

        $createdGroup = null;
        $createdDirectory = null;
        $temporary = null;
        $stored = false;
        try
        {
            if ($groupDirectory === null)
            {
                $createdGroup = $this->directory([$groupName], true);
                if ($createdGroup === null)
                {
                    return false;
                }
                $this->usage['directories']++;
            }

            if ($directory === null)
            {
                $createdDirectory = $this->directory([$groupName, $field], true);
                if ($createdDirectory === null)
                {
                    return false;
                }
                $directory = $createdDirectory;
                $this->usage['directories']++;
            }

            $destination = $this->file($directory, $name, true);
            if ($destination === null)
            {
                return false;
            }

            // Finish Joomla's move and permission checks before replacing an existing file.
            $temporary = $this->state->maintenancePath(UploadState::TEMP_UPLOAD_FILE);
            if (!File::upload($source, $temporary) || !@rename($temporary, $destination))
            {
                return false;
            }

            $stored = true;
            $this->usage['bytes'] += $this->fileSize($destination) - ($previousSize ?? 0);
            $this->usage['files'] += (int) ($previousSize === null);

            return true;
        }
        catch (FilesystemException)
        {
            return false;
        }
        finally
        {
            if (!$stored)
            {
                $this->usage['directories'] -= $this->removeEmptyDirectories($createdDirectory, $createdGroup);
            }

            if ($temporary !== null && is_file($temporary) && !@unlink($temporary))
            {
                throw new \RuntimeException('Cannot remove an interrupted RadicalForm upload.');
            }
        }
    }

    public function delete(string $group, string $field, string $name): bool
    {
        return $this->state->withLock(function () use ($group, $field, $name): bool
        {
            $groupName = 'rf-' . $group;
            $groupDirectory = $this->directory([$groupName]);
            $directory = $groupDirectory !== null ? $this->directory([$groupName, $field]) : null;
            $file = $directory !== null ? $this->file($directory, $name) : null;
            if ($file === null)
            {
                return true;
            }

            $state = $this->state->read();
            $this->recoverUntrackedMutations($state);
            $this->settleCompletedMutations($state);
            if (isset($state['mutations'][$group]))
            {
                $this->refreshGroupUsage($state, $group);
            }
            $size = $this->fileSize($file);
            $usage = $this->beginQuotaChange($state);

            $this->checkRecountRequired();
            $removed = @unlink($file);
            $removedDirectories = $removed ? $this->removeEmptyDirectories($directory, $groupDirectory) : 0;
            if ($usage !== null && $usage['files'] > 0 && $usage['bytes'] >= $size && $usage['directories'] >= $removedDirectories)
            {
                $state['usage'] = $usage;
                if ($removed)
                {
                    $state['usage']['files']--;
                    $state['usage']['bytes'] -= $size;
                    $state['usage']['directories'] -= $removedDirectories;
                    $this->applyGroupOperation($state, $group, $usage);
                }

                $this->state->write($state);
            }

            return $removed;
        });
    }

    private function removeEmptyDirectories(?string $directory, ?string $group): int
    {
        $removed = 0;
        foreach ([$directory, $group] as $path)
        {
            if ($path !== null && !is_link($path) && realpath($path) === $path && @rmdir($path))
            {
                $removed++;
            }
        }

        return $removed;
    }

    private function groupMutationLock(string $group): string
    {
        // Share a fixed set of locks so form submissions never leave a lock file per group.
        return UploadState::MUTATION_LOCK_PREFIX . substr(hash('sha256', $group), 0, 2) . '.lock';
    }

    private function hasActiveMutations(string $name): bool
    {
        $handle = $this->state->openLockFile($name);
        try
        {
            if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock))
            {
                return false;
            }

            if (!$wouldBlock)
            {
                throw new \RuntimeException('Cannot check active RadicalForm upload writers.');
            }

            return true;
        }
        finally
        {
            fclose($handle);
        }
    }

    private function measureDirectory(string $directory, array &$usage, array $mutations = []): void
    {
        foreach ($mutations as $baseline)
        {
            foreach ($baseline as $key => $count)
            {
                $usage[$key] += $count;
            }
        }

        foreach (new \FilesystemIterator($directory, \FilesystemIterator::SKIP_DOTS) as $entry)
        {
            $name = $entry->getFilename();
            if ($entry->isLink() || ($directory === $this->root && (UploadState::isMaintenanceEntry($name)
                || (str_starts_with($name, 'rf-') && isset($mutations[substr($name, 3)])))))
            {
                continue;
            }

            $path = $this->resolveChild($directory, $entry->getPathname());
            if ($path === null)
            {
                continue;
            }

            if (is_dir($path))
            {
                $usage['directories']++;
                $this->measureDirectory($path, $usage);
            }
            elseif (is_file($path))
            {
                $usage['files']++;
                $usage['bytes'] += $this->fileSize($path);
            }
        }
    }

    private function measureGroup(string $group): array
    {
        clearstatcache(true);
        $usage = UploadState::EMPTY_USAGE;
        $path = $this->resolveChild($this->root, $this->join($this->root, 'rf-' . $group));
        if ($path !== null && is_dir($path))
        {
            $usage['directories']++;
            $this->measureDirectory($path, $usage);
        }
        elseif ($path !== null && is_file($path))
        {
            $usage['files']++;
            $usage['bytes'] += $this->fileSize($path);
        }

        return $usage;
    }

    private function fileSize(string $file): int
    {
        clearstatcache(true, $file);
        $size = @filesize($file);
        if ($size === false)
        {
            throw new \RuntimeException('Cannot measure a RadicalForm upload file.');
        }

        return $size;
    }

    private function cleanExpired(int $cutoff, array $mutations): void
    {
        $lock = $this->state->openLockFile(UploadState::MUTATION_LOCK_FILE);
        try
        {
            foreach (@scandir($this->root) ?: [] as $name)
            {
                if (!preg_match('/\Arf-' . self::GROUP_PATTERN . '\z/', $name) || isset($mutations[substr($name, 3)]))
                {
                    continue;
                }

                $directory = $this->directory([$name]);
                $modified = $directory !== null ? @filemtime($directory) : false;
                if ($modified !== false && $modified < $cutoff)
                {
                    // Only an untracked writer requires pausing cleanup for all groups.
                    if (!flock($lock, LOCK_EX | LOCK_NB))
                    {
                        return;
                    }
                    try
                    {
                        $this->removeDirectory($directory);
                    }
                    finally
                    {
                        flock($lock, LOCK_UN);
                    }
                }
            }
        }
        finally
        {
            fclose($lock);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (is_link($directory) || realpath($directory) !== $directory)
        {
            return;
        }

        foreach (@scandir($directory) ?: [] as $name)
        {
            if ($name === '.' || $name === '..')
            {
                continue;
            }

            $path = $this->resolveChild($directory, $this->join($directory, $name));
            if ($path === null)
            {
                continue;
            }

            if (is_dir($path))
            {
                $this->removeDirectory($path);
            }
            elseif (is_file($path))
            {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }

    private function join(string $directory, string $name): string
    {
        return rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }

    private function resolveChild(string $directory, string $candidate): ?string
    {
        $path = !is_link($candidate) ? realpath($candidate) : false;

        return $path !== false && dirname($path) === $directory ? $path : null;
    }
}
