<?php

namespace Joomla\Plugin\System\RadicalForm\Helper;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Filesystem\Path;

\defined('_JEXEC') or die;

/** Shared by the installer and upload requests, including during an upgrade. */
final class UploadState
{
    public const GROUP_PATTERN = '(?:[1-9][0-9]{0,18}|v2-[a-f0-9]{64})';

    private const LOCK_FILE = '.radicalform-upload.lock';
    public const MUTATION_LOCK_FILE = '.radicalform-upload-mutation.lock';
    public const MUTATION_LOCK_PREFIX = '.radicalform-upload-mutation-';
    public const RECOUNT_FILE = '.radicalform-upload-recount';
    public const LEGACY_FILE = '.radicalform-upload-state.php';
    public const LEGACY_TEMP_FILE = '.radicalform-upload-state.tmp.php';
    public const TEMP_UPLOAD_FILE = '.radicalform-upload-in-progress';
    private const MAX_CUSTOM_DATA_BYTES = 65535;
    public const MAX_TRACKED_MUTATIONS = 128;
    public const UPLOADS_PER_CLIENT_PER_MINUTE = 60;
    public const UPLOADS_PER_STORAGE_PER_MINUTE = 300;
    public const EMPTY_USAGE = ['bytes' => 0, 'files' => 0, 'directories' => 0];

    private readonly string $storageId;
    private int $extensionId;
    private ?string $previous = null;

    private function __construct(public readonly string $root, private readonly DatabaseInterface $db)
    {
        // A change of upload directory must invalidate the cached quota.
        $this->storageId = hash('sha256', $root);
    }

    public static function open(string $path, DatabaseInterface $db): ?self
    {
        $root = $path !== '' && !str_contains($path, "\0") ? realpath($path) : false;

        // Joomla's filesystem methods must not rewrite the canonical storage path.
        return $root !== false && is_dir($root) && Path::clean($root) === $root ? new self($root, $db) : null;
    }

    public function withLock(callable $operation): mixed
    {
        $handle = $this->acquireLock();
        try
        {
            return $operation();
        }
        finally
        {
            $this->previous = null;
            fclose($handle);
        }
    }

    /** @return resource */
    public function acquireLock(string $name = self::LOCK_FILE, int $mode = LOCK_EX)
    {
        $handle = $this->openLockFile($name);
        try
        {
            $deadline = hrtime(true) + 1_000_000_000;
            while (!flock($handle, $mode | LOCK_NB, $wouldBlock))
            {
                if (!$wouldBlock || hrtime(true) >= $deadline)
                {
                    throw new \RuntimeException('RadicalForm upload storage is busy.');
                }
                usleep(20_000);
            }

            return $handle;
        }
        catch (\Throwable $error)
        {
            fclose($handle);
            throw $error;
        }
    }

    /** @return resource */
    public function openLockFile(string $name)
    {
        if (!str_ends_with($name, '.lock'))
        {
            throw new \InvalidArgumentException('Invalid RadicalForm lock file name.');
        }

        $path = $this->maintenancePath($name);
        $handle = @fopen($path, 'c+b');
        if ($handle === false)
        {
            throw new \RuntimeException('Cannot open the RadicalForm upload lock.');
        }

        return $handle;
    }

    /** Always read the current row under the storage lock, bypassing Joomla's plugin cache. */
    public function read(): array
    {
        return $this->loadState()
            ?? ['checked' => 0, 'usage' => null, 'minute' => 0, 'attempts' => 0, 'clients' => [], 'mutations' => []];
    }

    /** Called under the same lock by the installer. A retry must not roll back newer counters. */
    public function import(array $legacy): void
    {
        $state = $this->normalize($legacy);
        if ($state === null)
        {
            throw new \RuntimeException('Unrecognised legacy RadicalForm upload counters.');
        }
        if ($this->loadState() !== null)
        {
            return;
        }

        $this->write($state);
        if ($this->loadState() !== $state)
        {
            throw new \RuntimeException('Cannot verify the imported RadicalForm upload state.');
        }
    }

    private function loadState(): ?array
    {
        $db = $this->db;
        $query = $db->createQuery()
            ->select($db->quoteName(['extension_id', 'custom_data']))
            ->from($db->quoteName('#__extensions'))
            ->where([
                $db->quoteName('type') . ' = ' . $db->quote('plugin'),
                $db->quoteName('folder') . ' = ' . $db->quote('system'),
                $db->quoteName('element') . ' = ' . $db->quote('radicalform'),
                $db->quoteName('client_id') . ' = 0',
            ]);
        $row = $db->setQuery($query)->loadObject();
        if (empty($row->extension_id) || !is_string($row->custom_data ?? null))
        {
            throw new \RuntimeException('Cannot read the RadicalForm extension record.');
        }

        $this->extensionId = (int) $row->extension_id;
        $this->previous = $row->custom_data;
        $record = json_decode($this->previous, true)['radicalform_upload'] ?? null;

        return ($record['root'] ?? null) === $this->storageId ? $this->normalize($record['state'] ?? null) : null;
    }

    private function normalize(mixed $state): ?array
    {
        if (!is_array($state) || !is_int($state['checked'] ?? null) || !is_int($state['minute'] ?? null)
            || !is_int($state['attempts'] ?? null) || $state['attempts'] < 0
            || !is_array($state['clients'] ?? null))
        {
            return null;
        }

        $attempts = 0;
        foreach ($state['clients'] as $client => $count)
        {
            if (!is_string($client) || strlen($client) !== 64 || !ctype_xdigit($client) || !is_int($count)
                || $count < 1 || $count > self::UPLOADS_PER_CLIENT_PER_MINUTE)
            {
                $attempts = -1;
                break;
            }
            $attempts += $count;
        }

        if ($attempts !== $state['attempts'] || $attempts > self::UPLOADS_PER_STORAGE_PER_MINUTE)
        {
            $state['minute'] = 0;
            $state['attempts'] = 0;
            $state['clients'] = [];
        }

        $mutations = $state['mutations'] ?? [];
        $state['mutations'] = [];
        if (array_key_exists('mutation', $state))
        {
            // The previous format did not save which group was changed.
            unset($state['mutation']);
            $state['usage'] = null;
        }
        if (is_array($mutations) && count($mutations) <= self::MAX_TRACKED_MUTATIONS)
        {
            foreach ($mutations as $group => $baseline)
            {
                if (preg_match('/\A' . self::GROUP_PATTERN . '\z/', (string) $group) && $this->validUsage($baseline))
                {
                    $state['mutations'][$group] = $baseline;
                }
            }
        }
        $state['usage'] = $state['mutations'] === $mutations && $this->validUsage($state['usage'] ?? null) ? $state['usage'] : null;

        return $state;
    }

    private function validUsage(mixed $usage): bool
    {
        return is_array($usage) && count($usage) === count(self::EMPTY_USAGE)
            && is_int($usage['bytes'] ?? null) && $usage['bytes'] >= 0
            && is_int($usage['files'] ?? null) && $usage['files'] >= 0
            && is_int($usage['directories'] ?? null) && $usage['directories'] >= 0;
    }

    /** Update only our key. Preserve the JSON types of other extension data. */
    public function write(array $state): void
    {
        $previous = $this->previous;
        if ($previous === null)
        {
            throw new \LogicException('Read the RadicalForm upload state before writing it.');
        }

        $data = $previous === '' ? new \stdClass() : json_decode($previous);
        if ($data === [])
        {
            $data = new \stdClass();
        }
        if (!$data instanceof \stdClass)
        {
            throw new \RuntimeException('Unrecognised RadicalForm extension data.');
        }

        $data->radicalform_upload = ['root' => $this->storageId, 'state' => $state];
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        if ($payload === false || strlen($payload) > self::MAX_CUSTOM_DATA_BYTES)
        {
            throw new \RuntimeException('Cannot encode the RadicalForm upload state within the database size limit.');
        }
        if ($payload === $previous)
        {
            return;
        }

        // Other extension writers do not take our file lock. Compare the original bytes before replacing them.
        $db = $this->db;
        $extensionId = $this->extensionId;
        $expected = $db->getServerType() === 'mysql' ? 'CAST(:previous AS BINARY)' : ':previous';
        $query = $db->createQuery()
            ->update($db->quoteName('#__extensions'))
            ->set($db->quoteName('custom_data') . ' = :payload')
            ->where($db->quoteName('extension_id') . ' = :extensionId')
            ->where($db->quoteName('custom_data') . ' = ' . $expected)
            ->bind(':payload', $payload)
            ->bind(':extensionId', $extensionId, ParameterType::INTEGER)
            ->bind(':previous', $previous);
        if (!$db->setQuery($query)->execute() || (int) $db->getAffectedRows() !== 1)
        {
            throw new \RuntimeException('Cannot save the RadicalForm upload state.');
        }

        $this->previous = $payload;
    }

    public function maintenancePath(string $name): string
    {
        if (!self::isMaintenanceEntry($name))
        {
            throw new \InvalidArgumentException('Invalid RadicalForm maintenance file name.');
        }

        $path = rtrim($this->root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path)))
        {
            throw new \RuntimeException('Invalid RadicalForm upload state path.');
        }

        return $path;
    }

    public static function isMaintenanceEntry(string $name): bool
    {
        return in_array($name, [self::LOCK_FILE, self::MUTATION_LOCK_FILE, self::RECOUNT_FILE,
            self::TEMP_UPLOAD_FILE, self::LEGACY_FILE, self::LEGACY_TEMP_FILE], true)
            || (str_starts_with($name, self::MUTATION_LOCK_PREFIX)
                && preg_match('/\A[0-9a-f]{2}\.lock\z/', substr($name, strlen(self::MUTATION_LOCK_PREFIX))) === 1);
    }
}
