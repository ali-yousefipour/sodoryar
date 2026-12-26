-- Remove legacy application-size ceilings from registry staging and previews.
ALTER TABLE registry_import_staging
  MODIFY source_file LONGBLOB NULL,
  MODIFY preview_data LONGTEXT NULL;
