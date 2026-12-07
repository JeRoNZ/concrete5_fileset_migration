# Concrete CMS Fileset Migration
Migrate concrete 5.6 file sets and files to 9.5

The concrete5 migration tools (https://github.com/concrete5/addon_migration_tool) do not handle file sets. This code will transfer the file sets across to concrete CMS version 9. It maintains the database ID used in concrete5.6, thus any blocks you have that may have a file set ID will continue to function and will be pointed at the correct file set.

In this repo, there are two things:
- A tool that exports fileset and file data for conrete5 version 6.
- A package that installs a console command that will import the fileset data and files for Concrete CMS version 9


## How to use:

### Version 5.6
- Copy the files tools/fileset.php to the tools folder of your concrete5 version 6 install.
- Clear the cache
- Go to the file manager, and search for any files that are not in a file set, and add them to an "import" set, or whatever name you want
- Point your browser at /index.php/tools/required/fileset
- Save the json file to the root of your version 9 install.

### Version 9
- On your Concrete CMS version 9 system, install the "fileset" package.
- Upload the json file to the root folder of your V9 Concrete CMS install, if you saved the downlad somewhere else.
- Backup your database and files.
- Backup your database and files.
- Backup your database and files.
- Run the console command concrete/bin/concrete5 fileset:import --help

### Notes
In the file manager, folders are created that correspond to the file sets. This is purely for convenience.

By default, thumbnails are not created during the import process. It's worth checking what thumbnails are configured in the dashboard before you import, and removing those you won't use otherwise resources are wasted when creating redundant thumbnails. 

Use the --thumbnails switch to force creation at run time, otherwise use the standard c5:file:rescan task once the import is complete.

I experienced a memory leak of quite severe proportions when running the import process, so to get around this, I added the ability to skip and limit how many files and file sets are imported. see --help for more details.
