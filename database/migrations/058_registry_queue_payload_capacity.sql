-- Keep queued multi-bank vehicle previews without the previous MEDIUMTEXT ceiling.
ALTER TABLE registry_import_queue MODIFY payload LONGTEXT NULL;
