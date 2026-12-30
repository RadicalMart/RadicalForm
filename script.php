<?php
/*
 * @package   RadicalMart - Variability
 * @version   __DEPLOY_VERSION__
 * @author    Dmitriy Vasyukov - https://fictionlabs.ru
 * @copyright Copyright (c) 2023 Fictionlabs. All rights reserved.
 * @license   GNU/GPL license: http://www.gnu.org/copyleft/gpl.html
 * @link      https://fictionlabs.ru/
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Application\AdministratorApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\Installer;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Version;
use Joomla\Database\DatabaseDriver;
use Joomla\Database\ParameterType;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Filesystem\File;
use Joomla\Filesystem\Folder;
use Joomla\Filesystem\Path;
use Joomla\Plugin\System\RadicalForm\Helper\UploadState;

return new class () implements ServiceProviderInterface {
	public function register(Container $container)
	{
		$container->set(InstallerScriptInterface::class, new class ($container->get(AdministratorApplication::class)) implements InstallerScriptInterface {
			/**
			 * The application object
			 *
			 * @var  AdministratorApplication
			 *
			 * @since  __DEPLOY_VERSION__
			 */
			protected AdministratorApplication $app;

			/**
			 * The Database object.
			 *
			 * @var   DatabaseDriver
			 *
			 * @since  __DEPLOY_VERSION__
			 */
			protected DatabaseDriver $db;

            private const LEGACY_UPDATE_SITE_URLS = [
                'https://hika.su/update/free/radicalform.xml',
                'https://hika.su/update/free/plg_radicalform.xml',
            ];

            private bool $repairingInstallation = false;
            private string $uploadStoragePath = '';
            private const LEGACY_UPLOAD_HEADER = "<?php http_response_code(404); exit; ?>\n";

			/**
			 * Minimum Joomla version required to install the extension.
			 *
			 * @var  string
			 *
			 * @since  __DEPLOY_VERSION__
			 */
			protected string $minimumJoomla = '5.2';

			/**
			 * Minimum PHP version required to install the extension.
			 *
			 * @var  string
			 *
			 * @since  __DEPLOY_VERSION__
			 */
			protected string $minimumPhp = '8.2';

			/**
			 * Constructor.
			 *
			 * @param   AdministratorApplication  $app  The application object.
			 *
			 * @since __DEPLOY_VERSION__
			 */
			public function __construct(AdministratorApplication $app)
			{
				$this->app = $app;
				$this->db  = Factory::getContainer()->get('DatabaseDriver');
			}

			/**
			 * Function called after the extension is installed.
			 *
			 * @param   InstallerAdapter  $adapter  The adapter calling this method
			 *
			 * @return  boolean  True on success
			 *
			 * @since   __DEPLOY_VERSION__
			 */
			public function install(InstallerAdapter $adapter): bool
			{
				$this->enablePlugin($adapter);

				return true;
			}

			/**
			 * Function called after the extension is updated.
			 *
			 * @param   InstallerAdapter  $adapter  The adapter calling this method
			 *
			 * @return  boolean  True on success
			 *
			 * @since   __DEPLOY_VERSION__
			 */
			public function update(InstallerAdapter $adapter): bool
			{
				return true;
			}

			/**
			 * Function called after the extension is uninstalled.
			 *
			 * @param   InstallerAdapter  $adapter  The adapter calling this method
			 *
			 * @return  boolean  True on success
			 *
			 * @since   __DEPLOY_VERSION__
			 */
			public function uninstall(InstallerAdapter $adapter): bool
			{
				return true;
			}

			/**
			 * Function called before extension installation/update/removal procedure commences.
			 *
			 * @param   string            $type     The type of change (install or discover_install, update, uninstall)
			 * @param   InstallerAdapter  $adapter  The adapter calling this method
			 *
			 * @return  boolean  True on success
			 *
			 * @since   __DEPLOY_VERSION__
			 */
			public function preflight(string $type, InstallerAdapter $adapter): bool
			{
				// Check compatible
				if (!$this->checkCompatible())
				{
					return false;
				}

                // Joomla can use the install route to repair an existing plugin with missing files.
                $this->repairingInstallation = $type === 'install' && $this->findExtensionId($adapter) !== 0;

				return true;
			}

			/**
			 * Function called after extension installation/update/removal procedure commences.
			 *
			 * @param   string            $type     The type of change (install or discover_install, update, uninstall)
			 * @param   InstallerAdapter  $adapter  The adapter calling this method
			 *
			 * @return  boolean  True on success
			 *
			 * @since   __DEPLOY_VERSION__
			 */
			public function postflight(string $type, InstallerAdapter $adapter): bool
			{
				$installer = $adapter->getParent();
				if ($type !== 'uninstall')
				{
					// Parse layouts
					if (isset($installer->getManifest()->layouts))
					{
						$this->parseLayouts($installer->getManifest()->layouts, $installer);
					}
				}
				else
				{
					// Remove layouts
					if (isset($installer->getManifest()->layouts))
					{
						$this->removeLayouts($installer->getManifest()->layouts);
					}
				}

				if ($type !== 'uninstall')
				{
					// Prepare RadicalForm plugins settings
					$this->prepareSettings($type);
				}

                if ($type === 'update' || ($type === 'install' && $this->repairingInstallation))
                {
                    if ($this->uploadStoragePath !== '')
                    {
                        try
                        {
                            require_once $installer->getPath('extension_root') . '/src/Helper/UploadState.php';
                            $this->migrateUploadState();
                        }
                        catch (Throwable)
                        {
                            $adapter->loadLanguage($installer->getPath('source'));
                            Factory::getApplication()->enqueueMessage(Text::_('PLG_RADICALFORM_UPLOAD_STATE_MIGRATION_FAILED'), 'warning');
                        }
                    }

                    try
                    {
                        $this->migrateUpdateSites($adapter);
                    }
                    catch (Throwable)
                    {
                        // Prevent Joomla from reusing a legacy site after rollback.
                        $manifest = $installer->getManifest();
                        unset($manifest->updateservers);
                        $adapter->loadLanguage($installer->getPath('source'));
                        Factory::getApplication()->enqueueMessage(
                            Text::_('PLG_RADICALFORM_UPDATE_SITE_MIGRATION_FAILED'),
                            'warning'
                        );
                    }
                }

				return true;
			}

            private function migrateUploadState(): void
            {
                $storage = UploadState::open($this->uploadStoragePath, $this->db);
                if ($storage === null)
                {
                    throw new RuntimeException('Invalid RadicalForm upload directory.');
                }

                // Avoid creating a lock on sites that have never used file uploads.
                if (!is_file($storage->maintenancePath(UploadState::LEGACY_FILE))
                    && !is_file($storage->maintenancePath(UploadState::LEGACY_TEMP_FILE)))
                {
                    return;
                }

                $storage->withLock(function () use ($storage): void
                {
                    $legacy = $storage->maintenancePath(UploadState::LEGACY_FILE);
                    if (is_file($legacy))
                    {
                        // Read the previous format as data only, within the old 64 KiB limit.
                        $raw = @file_get_contents($legacy, false, null, 0, 65537);
                        if ($raw === false || strlen($raw) > 65536 || !str_starts_with($raw, self::LEGACY_UPLOAD_HEADER))
                        {
                            throw new RuntimeException('Unrecognised legacy RadicalForm upload state.');
                        }

                        $state = json_decode(substr($raw, strlen(self::LEGACY_UPLOAD_HEADER)), true, 512, JSON_THROW_ON_ERROR);
                        if (!is_array($state))
                        {
                            throw new RuntimeException('Invalid legacy RadicalForm upload state.');
                        }
                        $storage->import($state);
                        if (!@unlink($legacy))
                        {
                            throw new RuntimeException('Cannot remove the legacy RadicalForm upload state.');
                        }
                    }

                    $temporary = $storage->maintenancePath(UploadState::LEGACY_TEMP_FILE);
                    if (is_file($temporary))
                    {
                        // An interrupted write may have stopped before completing the header.
                        $prefix = @file_get_contents($temporary, false, null, 0, strlen(self::LEGACY_UPLOAD_HEADER));
                        if ($prefix === false || !str_starts_with(self::LEGACY_UPLOAD_HEADER, $prefix) || !@unlink($temporary))
                        {
                            throw new RuntimeException('Cannot remove the temporary legacy RadicalForm upload state.');
                        }
                    }
                });
            }

            private function findExtensionId(InstallerAdapter $adapter, bool $lock = false): int
            {
                $db = $this->db;
                $query = $db->createQuery()
                    ->select($db->quoteName('extension_id'))
                    ->from($db->quoteName('#__extensions'))
                    ->where([
                        $db->quoteName('type') . ' = ' . $db->quote('plugin'),
                        $db->quoteName('element') . ' = ' . $db->quote($adapter->getElement()),
                        $db->quoteName('folder') . ' = ' . $db->quote((string) $adapter->getManifest()['group']),
                        $db->quoteName('client_id') . ' = 0',
                    ]);

                return (int) $db->setQuery($lock ? $query . ' FOR UPDATE' : $query)->loadResult();
            }

            private function migrateUpdateSites(InstallerAdapter $adapter): void
            {
                $db = $this->db;
                $db->transactionStart(true);

                try
                {
                    $extensionId = $this->findExtensionId($adapter, true);
                    $servers = $adapter->getManifest()->updateservers->server;
                    if (!$extensionId || count($servers) !== 1 || trim((string) $servers[0]) === '')
                    {
                        throw new RuntimeException('Missing RadicalForm extension or update site.');
                    }

                    $legacySites = $this->findLegacyUpdateSites($extensionId);
                    $hasEnabledLegacySite = (bool) array_filter(array_column($legacySites, 'enabled_link'));

                    // Joomla may otherwise change the URL of a shared site after postflight.
                    $this->linkUpdateSite($servers[0], $extensionId, $hasEnabledLegacySite);
                    $this->removeLegacyUpdateSites($extensionId, array_keys($legacySites));
                    $db->transactionCommit(true);
                }
                catch (Throwable $exception)
                {
                    $db->transactionRollback(true);

                    throw $exception;
                }
            }

            private function linkUpdateSite(SimpleXMLElement $server, int $extensionId, bool $enableExisting): void
            {
                $db = $this->db;
                $location = trim((string) $server);
                $query = $db->createQuery()
                    ->select($db->quoteName(['update_site_id', 'enabled', 'location']))
                    ->from($db->quoteName('#__update_sites'))
                    ->where($db->quoteName('location') . ' = :location')
                    ->bind(':location', $location);
                $site = $db->setQuery($query)->loadObject();

                if (!$site)
                {
                    $site = (object) [
                        'name'     => (string) $server['name'],
                        'type'     => (string) $server['type'],
                        'location' => $location,
                        'enabled'  => 1,
                    ];
                    $db->insertObject('#__update_sites', $site, 'update_site_id');
                }
                elseif ($site->location !== $location)
                {
                    throw new RuntimeException('The update site URL differs in case.');
                }
                elseif ($enableExisting && (int) $site->enabled !== 1)
                {
                    $site->enabled = 1;
                    $site->last_check_timestamp = 0;
                    $db->updateObject('#__update_sites', $site, 'update_site_id');
                }

                $siteId = (int) ($site->update_site_id ?? 0);
                if (!$siteId)
                {
                    throw new RuntimeException('The SovMart update site ID was not found.');
                }

                $query = $db->createQuery()
                    ->select($db->quoteName('update_site_id'))
                    ->from($db->quoteName('#__update_sites_extensions'))
                    ->where($db->quoteName('update_site_id') . ' = :siteId')
                    ->where($db->quoteName('extension_id') . ' = :extensionId')
                    ->bind(':siteId', $siteId, ParameterType::INTEGER)
                    ->bind(':extensionId', $extensionId, ParameterType::INTEGER);

                if (!$db->setQuery($query)->loadResult())
                {
                    $link = (object) ['update_site_id' => $siteId, 'extension_id' => $extensionId];
                    $db->insertObject('#__update_sites_extensions', $link);
                }
            }

            private function findLegacyUpdateSites(int $extensionId): array
            {
                $db = $this->db;
                $query = $db->createQuery()
                    ->select($db->quoteName(['site.update_site_id', 'site.location']))
                    ->select($db->quoteName('link.extension_id', 'enabled_link'))
                    ->from($db->quoteName('#__update_sites', 'site'))
                    ->leftJoin(
                        $db->quoteName('#__update_sites_extensions', 'link'),
                        $db->quoteName('link.update_site_id') . ' = ' . $db->quoteName('site.update_site_id')
                        . ' AND ' . $db->quoteName('link.extension_id') . ' = :extensionId'
                        . ' AND ' . $db->quoteName('site.enabled') . ' = 1'
                    )
                    ->whereIn($db->quoteName('site.location'), self::LEGACY_UPDATE_SITE_URLS, ParameterType::STRING)
                    ->bind(':extensionId', $extensionId, ParameterType::INTEGER);

                // URL paths are case-sensitive even when the database collation isn't.
                return array_filter(
                    $db->setQuery($query)->loadAssocList('update_site_id'),
                    static fn(array $site): bool => in_array($site['location'], self::LEGACY_UPDATE_SITE_URLS, true)
                );
            }

            private function removeLegacyUpdateSites(int $extensionId, array $siteIds): void
            {
                if (!$siteIds)
                {
                    return;
                }

                $db = $this->db;
                $siteIdColumn = $db->quoteName('update_site_id');
                $extensionIdColumn = $db->quoteName('extension_id');
                $linksTable = $db->quoteName('#__update_sites_extensions');

                $query = $db->createQuery()
                    ->delete($linksTable)
                    ->whereIn($siteIdColumn, $siteIds)
                    ->where($extensionIdColumn . ' = :extensionId')
                    ->bind(':extensionId', $extensionId, ParameterType::INTEGER);
                $db->setQuery($query)->execute();

                $linkedSites = $db->createQuery()->select($siteIdColumn)->from($linksTable);
                $unlinkedSite = $siteIdColumn . ' NOT IN (' . $linkedSites . ')';

                $query = $db->createQuery()
                    ->delete($db->quoteName('#__updates'))
                    ->whereIn($siteIdColumn, $siteIds)
                    ->where('(' . $extensionIdColumn . ' = :extensionId OR ' . $unlinkedSite . ')')
                    ->bind(':extensionId', $extensionId, ParameterType::INTEGER);
                $db->setQuery($query)->execute();

                $query = $db->createQuery()
                    ->delete($db->quoteName('#__update_sites'))
                    ->whereIn($siteIdColumn, $siteIds)
                    ->where($unlinkedSite);
                $db->setQuery($query)->execute();
            }

			/**
			 * Method to check compatible.
			 *
			 * @return  bool True on success, False on failure.
			 *
			 * @throws  \Exception
			 *
			 * @since  __DEPLOY_VERSION__
			 */
			protected function checkCompatible(): bool
			{
				$app = Factory::getApplication();

				// Check joomla version
				if (!(new Version())->isCompatible($this->minimumJoomla))
				{
					$app->enqueueMessage(Text::sprintf('PLG_RADICALFORM_WRONG_JOOMLA', $this->minimumJoomla),
						'error');

					return false;
				}

				// Check PHP
				if (!(version_compare(PHP_VERSION, $this->minimumPhp) >= 0))
				{
					$app->enqueueMessage(Text::sprintf('PLG_RADICALFORM_WRONG_PHP', $this->minimumPhp),
						'error');

					return false;
				}

				return true;
			}

			/**
			 * Enable plugin after installation.
			 *
			 * @param   InstallerAdapter  $adapter  Parent object calling object.
			 *
			 * @since  __DEPLOY_VERSION__
			 */
			protected function enablePlugin(InstallerAdapter $adapter)
			{
				// Prepare plugin object
				$plugin          = new \stdClass();
				$plugin->type    = 'plugin';
				$plugin->element = $adapter->getElement();
				$plugin->folder  = (string) $adapter->getParent()->manifest->attributes()['group'];
				$plugin->enabled = 1;

				// Update record
				$this->db->updateObject('#__extensions', $plugin, ['type', 'element', 'folder']);
			}

			/**
			 * Method to parse through a layouts element of the installation manifest and take appropriate action.
			 *
			 * @param   SimpleXMLElement|null  $element    The XML node to process.
			 * @param   Installer|null         $installer  Installer calling object.
			 *
			 * @return  bool  True on success.
			 *
			 * @since  __DEPLOY_VERSION__
			 */
				public function parseLayouts(?SimpleXMLElement $element = null, ?Installer $installer = null): bool
			{
				if (!$element || !count($element->children()))
				{
					return false;
				}

				// Get destination
				$folder      = ((string) $element->attributes()->destination) ? '/' . $element->attributes()->destination : null;
				$destination = Path::clean(JPATH_ROOT . '/layouts' . $folder);

				// Get source
				$folder = (string) $element->attributes()->folder;
				$source = ($folder && file_exists($installer->getPath('source') . '/' . $folder)) ?
					$installer->getPath('source') . '/' . $folder : $installer->getPath('source');

				// Prepare files
				$copyFiles = [];
				foreach ($element->children() as $file)
				{
					$path['src']  = Path::clean($source . '/' . $file);
					$path['dest'] = Path::clean($destination . '/' . $file);

					// Is this path a file or folder?
					$path['type'] = $file->getName() === 'folder' ? 'folder' : 'file';
					if (basename($path['dest']) !== $path['dest'])
					{
						$newdir = dirname($path['dest']);
						if (!Folder::create($newdir))
						{
							Log::add(Text::sprintf('JLIB_INSTALLER_ERROR_CREATE_DIRECTORY', $newdir), Log::WARNING, 'jerror');

							return false;
						}
					}

					$copyFiles[] = $path;
				}

				return $installer->copyFiles($copyFiles, true);
			}

			/**
			 * Method to parse through a layouts element of the installation manifest and remove the files that were installed.
			 *
			 * @param   SimpleXMLElement|null  $element  The XML node to process.
			 *
			 * @return  bool  True on success.
			 *
			 * @since  __DEPLOY_VERSION__
			 */
				protected function removeLayouts(?SimpleXMLElement $element = null): bool
			{
				if (!$element || !count($element->children()))
				{
					return false;
				}

				// Get the array of file nodes to process
				$files = $element->children();

				// Get source
				$folder = ((string) $element->attributes()->destination) ? '/' . $element->attributes()->destination : null;
				$source = Path::clean(JPATH_ROOT . '/layouts' . $folder);

				// Process each file in the $files array (children of $tagName).
				foreach ($files as $file)
				{
					$path = Path::clean($source . '/' . $file);

					// Actually delete the files/folders
					if (is_dir($path))
					{
						$val = Folder::delete($path);
					}
					else
					{
						$val = File::delete($path);
					}

					if ($val === false)
					{
						Log::add('Failed to delete ' . $path, Log::WARNING, 'jerror');

						return false;
					}
				}

				if (!empty($folder))
				{
					Folder::delete($source);
				}

				return true;
			}

			/**
			 * Method for create real unique id
			 *
			 * @param   int  $lenght
			 *
			 * @return string
			 *
			 * @throws \Random\RandomException
			 *
			 * @since   1.0.0
			 */
			public function uniqidReal($lenght = 23)
			{
				if (function_exists("random_bytes"))
				{
					$bytes = random_bytes(ceil($lenght / 2));
				}
				elseif (function_exists("openssl_random_pseudo_bytes"))
				{
					$bytes = openssl_random_pseudo_bytes(ceil($lenght / 2));
				}
				else
				{
					throw new \Exception("no cryptographically secure random function available");
				}

				return substr(bin2hex($bytes), 0, $lenght);
			}

			/**
			 * Method for prepare settings.
			 *
			 * @param   string  $type  The type of change (install or discover_install, update, uninstall)
			 *
			 * @since   __DEPLOY_VERSION__
			 */
			function prepareSettings(string $type)
			{
				$db    = Factory::getContainer()->get('DatabaseDriver');
				$query = $db->getQuery(true);
				$query->update('#__extensions')->set('enabled=1')->where('type=' . $db->q('plugin'))->where('element=' . $db->q('radicalform'));
				$db->setQuery($query)->execute();

				try
				{
					// Get the params for the radicalform plugin
					$params = $db->setQuery(
						$db->getQuery(true)
							->select($db->quoteName('params'))
							->from($db->quoteName('#__extensions'))
							->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
							->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
							->where($db->quoteName('element') . ' = ' . $db->quote('radicalform'))
					)->loadResult();
				}
				catch (Exception $e)
				{
					echo Text::sprintf('JLIB_DATABASE_ERROR_FUNCTION_FAILED', $e->getCode(), $e->getMessage()) . '<br />';

					return false;
				}

				$params = json_decode($params, true);

                $this->uploadStoragePath = (string) ($params['uploadstorage'] ?? '');

				// set the directory to safe place
				if (!isset($params['uploadstorage']))
				{
					$params['uploadstorage'] = JPATH_ROOT . '/images/radicalform' . $this->uniqidReal();
					mkdir($params['uploadstorage']);
				}

				// change bytes to megabytes from previous version of plugin
				if (isset($params['maxfile']) && ($params['maxfile'] > 10000))
				{
					// here we think that this number is bytes
					$params['maxfile'] = (int) ($params['maxfile'] / 1048576);
				}

				// if we update from previous versions
				if ($type == "update")
				{
					if (!isset($params['attachfiles']))
					{
						$params['attachfiles'] = 1;
					}
				}

				if (!isset($params['uploadenabled']))
				{
					$params['uploadenabled'] = $type == "update" ? 1 : 0;
				}

				if (!isset($params['downloadpath']) || (trim($params['downloadpath']) == ""))
				{
					$params['downloadpath'] = "rfA" . $this->uniqidReal(3);
				}

				$params = json_encode($params);
				$query  = $db->getQuery(true)
					->update($db->quoteName('#__extensions'))
					->set($db->quoteName('params') . ' = ' . $db->quote($params))
					->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
					->where($db->quoteName('folder') . ' = ' . $db->quote('system'))
					->where($db->quoteName('element') . ' = ' . $db->quote('radicalform'));

				try
				{
					$db->setQuery($query)->execute();
				}
				catch (Exception $e)
				{
					echo Text::sprintf('JLIB_DATABASE_ERROR_FUNCTION_FAILED', $e->getCode(), $e->getMessage()) . '<br />';

					return false;
				}

				Factory::getApplication()->enqueueMessage(Text::_('PLG_RADICALFORM_WELCOME_MESSAGE'), 'notice');

				return true;
			}
		});
	}
};
