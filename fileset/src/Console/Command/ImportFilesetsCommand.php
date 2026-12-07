<?php

namespace Fileset\Console\Command;

use Concrete\Core\Entity\File\File as FileEntity;
use Concrete\Core\File\StorageLocation\StorageLocationFactory;
use Concrete\Core\Entity\File\Version;
use Concrete\Core\File\File;
use Concrete\Core\File\Filesystem;
use Concrete\Core\File\FolderItemList;
use Concrete\Core\File\Importer;
use Concrete\Core\File\Set\Set as FileSet;
use Concrete\Core\Support\Facade\Application;
use Concrete\Core\Support\Facade\DatabaseORM as dbORM;
use Concrete\Core\Tree\Node\Type\FileFolder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LifecycleEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Id\AssignedGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

// concrete/bin/concrete fileset:import [path/to/filesets.json]

/*
 * Imports file sets exported from the old concrete 5.6 site.
 *
 * It is imperative that this is run on a virgin concrete 9 system, or one that has no file sets defined.
 * This is because we are inserting the file sets directly into the database, using the original ID that they
 * had in the 5.6 system. This is the whole point: Any blocks etc that use a file set ID will transfer across
 * with that value intact, and we want to make sure that it exists in the 9 system.
 */

class ImportFilesetsCommand extends Command {
	protected function configure () {
		$this
			->setName('fileset:import')
			->setDescription('Import file sets (and their files) exported from the concrete 5.6 site')
			->addArgument('file', InputArgument::OPTIONAL, 'Path to the exported file sets JSON', DIR_BASE . '/filesets.json')
			->addOption('offset', 'o', InputOption::VALUE_REQUIRED, 'Skip this many file sets before starting', 0)
			->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Stop after this many file sets (0 = all)', 0)
			->addOption('force', null, InputOption::VALUE_NONE, 'Do not ask for confirmation')
			->addOption('thumbnails', null, InputOption::VALUE_NONE, 'Generate image thumbnails during import (off by default)')
			->setHelp(<<<EOT
Only run this on a site with no file sets defined: rows are written to the
FileSets table with their original 5.6 IDs (REPLACE INTO), overwriting any
existing set with the same ID.

Each file keeps its 5.6 ID (fID). A file whose ID is already in the database is
just added to the set. Anything else is downloaded from its original URL and
imported with that ID and its original prefix into a folder named after the
set, under a "File Sets" folder.

Image thumbnails are not generated during import by default (it is slow and
can be done in one pass afterwards with "c5:file:rescan"). Pass --thumbnails to
generate them inline instead.

Returns codes:
  0 operation completed successfully
  1 errors occurred
EOT
			);
	}

	protected function execute (InputInterface $input, OutputInterface $output) {
		$path = $input->getArgument('file');
		if (!is_file($path)) {
			$output->writeln('<error>File not found: ' . $path . '</error>');

			return 1;
		}

		$json = json_decode(file_get_contents($path), true);
		if (!is_array($json)) {
			$output->writeln('<error>Could not parse JSON in ' . $path . '</error>');

			return 1;
		}

		if (!$input->getOption('force')) {
			$question = new ConfirmationQuestion(
				'This writes file sets with their original IDs, overwriting any existing set with the same ID. Continue? [y/N] ',
				false
			);
			if (!$this->getHelper('question')->ask($input, $output, $question)) {
				return 1;
			}
		}

		set_time_limit(0);

		$app = Application::getFacadeApplication();
		$db = $app->make('database')->connection();
		/* @var $db \Concrete\Core\Database\Connection\Connection */
		$em = dbORM::entityManager();
		$tmpDir = $app->make('helper/file')->getTemporaryDirectory();

		$offset = (int) $input->getOption('offset');
		$limit = (int) $input->getOption('limit');
		$count = 0;
		$errors = 0;
		$thumbnails = (bool) $input->getOption('thumbnails');

		$restoreFileIDs = $this->preserveFileIDs($em);

		try {
			foreach (array_values($json) as $k => $item) {
				if ($offset > $k) {
					continue;
				}
				if ($limit && $count >= $limit) {
					break;
				}
				$count++;

				$name = $item['Name'] ? $item['Name'] : 'Other';
				$output->writeln(sprintf('[%d] %s (ID %d)', $k, $name, $item['ID']));

				$db->executeStatement('REPLACE INTO FileSets VALUES(?,?,?,?,?)', [
					$item['ID'], // This is imperative
					$name,
					1,
					1,
					0
				]);

				$set = FileSet::getByID($item['ID']);

				// Only created when a file actually has to be imported
				$folder = null;

				if (is_array($item['Files'] ?? null)) {
					foreach ($item['Files'] as $file) {
						$fID = (int) $file['ID'];

						// Already in the database (from this set or an earlier one): just add it to the set
						$f = $fID ? File::getByID($fID) : null;
						if ($f) {
							$set->addFileToSet($f);
							$output->writeln(sprintf('  existing: %d %s', $fID, $file['Filename']), OutputInterface::VERBOSITY_VERBOSE);
							if ($f->getApprovedVersion() && $f->getApprovedVersion()->getFileName() != $file['Filename']) {
								$output->writeln(sprintf('  <comment>fID %d is %s in the database but %s in the JSON</comment>', $fID, $f->getApprovedVersion()->getFileName(), $file['Filename']));
							}
							continue;
						}

						if (!$fID) {
							$output->writeln('  <error>No ID for ' . $file['URL'] . '</error>');
							$errors++;
							continue;
						}

						// Keep the prefix as a string so leading zeros survive
						$prefix = (int) $file['Prefix'] ? (string) $file['Prefix'] : null;

						if ($prefix !== null) {
							$sql = 'SELECT fID FROM FileVersions WHERE fvFilename=? AND fvPrefix=?';
							$row = $db->fetchAssociative($sql, [$file['Filename'], $prefix]);
							if ($row) {
								// The same physical file belongs to a different fID (listed twice on the old site).
								// Give this one its own copy, otherwise deleting either would delete both.
								$output->writeln(sprintf('  <comment>%s %s is already used by fID %d, importing fID %d with a new prefix</comment>', $prefix, $file['Filename'], $row['fID'], $fID));
								$prefix = null;
							} elseif ($this->storagePathExists($app, $prefix, $file['Filename'])) {
								// On disk but not in the database, e.g. left behind by an import that crashed.
								// The importer won't overwrite it, so remove the orphan first.
								$output->writeln(sprintf('  <comment>removing orphaned %s %s</comment>', $prefix, $file['Filename']));
								$this->storageFilesystem($app)->delete($app->make('helper/concrete/file')->prefix($prefix, $file['Filename']));
							}
						}

						$tmpFile = $tmpDir . DIRECTORY_SEPARATOR . basename($file['URL']);
						$data = @file_get_contents($file['URL']);
						if ($data === false || file_put_contents($tmpFile, $data) === false) {
							$output->writeln('  <error>Could not download ' . $file['URL'] . '</error>');
							$errors++;
							continue;
						}

						if ($folder === null) {
							$folder = $this->makeFolderIfNotExists($name, $this->getParentFolder());
						}

						$this->nextFileID = $fID;
						$imp = new Importer();
						$imp->setRescanThumbnailsOnImport($thumbnails);
						$fv = $imp->import($tmpFile, false, $folder, $prefix);
						$imp = null;
						$this->nextFileID = null;
						@unlink($tmpFile);

						if (!$fv instanceof Version) {
							$output->writeln('  <error>Could not import ' . $file['URL'] . ': ' . Importer::getErrorMessage($fv) . '</error>');
							$errors++;
							continue;
						}

						if (basename($file['URL']) != $file['Name']) {
							$fv->updateTitle($file['Name']);
						}

						if ($file['Desc']) {
							$fv->updateDescription($file['Desc']);
						}

						$set->addFileToSet($fv);
						$output->writeln(sprintf('  imported: %d %s', $fv->getFileID(), $file['Name']), OutputInterface::VERBOSITY_VERBOSE);
					}
				}

				/*
				 * Doctrine/concrete leaks memory over a long import. Clearing the entity manager after each set keeps it
				 * in check; if it still runs out, re-run with --offset to carry on from where it stopped.
				 * The request cache must be flushed too: it holds entities (e.g. file attribute keys) that clear() has
				 * just detached, and re-using those makes Doctrine treat them as new ("A new entity was found through
				 * the relationship ... FileValue#attribute_key").
				 */
				$set = null;
				$folder = null;
				$em->clear();
				$app->make('cache/request')->flush();
				gc_collect_cycles();
			}
		} finally {
			$restoreFileIDs();
		}

		$output->writeln(sprintf('Processed %d file set(s), %d error(s).', $count, $errors));

		return $errors ? 1 : 0;
	}

	/**
	 * The fID to give the next File entity that gets persisted (set around each import).
	 *
	 * @var int|null
	 */
	private $nextFileID;

	/*
	 * File::add() creates the File entity itself and leaves its fID to auto increment. To keep the 5.6 fID, switch the
	 * entity to assigned IDs for the duration of the import and set fID in a prePersist listener, which Doctrine calls
	 * before it reads the ID. Every File created while this is in place must have $this->nextFileID set.
	 *
	 * Returns a callable that puts things back.
	 */
	private function preserveFileIDs (EntityManagerInterface $em) {
		$metadata = $em->getClassMetadata(FileEntity::class);
		$generatorType = $metadata->generatorType;
		$idGenerator = $metadata->idGenerator;

		$metadata->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_NONE);
		$metadata->setIdGenerator(new AssignedGenerator());

		$command = $this;
		$listener = new class($command) {
			private $command;

			public function __construct ($command) {
				$this->command = $command;
			}

			public function prePersist (LifecycleEventArgs $args) {
				$entity = $args->getObject();
				if ($entity instanceof FileEntity && $entity->fID === null) {
					$entity->fID = $this->command->getNextFileID();
				}
			}
		};
		$em->getEventManager()->addEventListener([Events::prePersist], $listener);

		return function () use ($em, $metadata, $generatorType, $idGenerator, $listener) {
			$em->getEventManager()->removeEventListener([Events::prePersist], $listener);
			$metadata->setIdGeneratorType($generatorType);
			$metadata->setIdGenerator($idGenerator);
		};
	}

	public function getNextFileID () {
		return $this->nextFileID;
	}

	private function storageFilesystem ($app) {
		return $app->make(StorageLocationFactory::class)->fetchDefault()->getFileSystemObject();
	}

	private function storagePathExists ($app, $prefix, $filename) {
		return $this->storageFilesystem($app)->has($app->make('helper/concrete/file')->prefix($prefix, $filename));
	}

	private function getParentFolder () {
		$parent = FileFolder::getNodeByName('File Sets');
		if (!$parent) {
			$fs = new Filesystem();
			$root = $fs->getRootFolder();
			$parent = $fs->addFolder($root, 'File Sets');
		}

		return $parent;
	}

	private function makeFolderIfNotExists ($name, $parent) {
		// Cannot get by path, Have to filter by parent object and name
		$list = new FolderItemList();
		$list->filterByParentFolder($parent);
		$list->filterByType('file_folder');

		$results = $list->getResults();

		$child = false;
		foreach ($results as $r) {
			if ($r instanceof FileFolder) {
				/* @var $r FileFolder */
				if ($r->getTreeNodeName() == $name) {
					$child = $r;
					break;
				}
			}
		}
		if (!$child) {
			$child = FileFolder::add($name, $parent);
		}

		return $child;
	}
}
