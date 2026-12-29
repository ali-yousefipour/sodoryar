-- 061: give every existing branch its own service catalog and rate history.
-- Run after 060, with a verified backup, before deploying branch-aware application code.
-- Existing invoice items retain their immutable title and amount snapshots.
ALTER TABLE services
  ADD COLUMN branch_id BIGINT UNSIGNED NULL,
  ADD COLUMN catalog_key BIGINT UNSIGNED NULL,
  ADD KEY idx_service_branch (company_id,branch_id,is_active),
  ADD UNIQUE KEY uq_service_branch_catalog (company_id,branch_id,catalog_key);

UPDATE services s JOIN branches b ON b.company_id=s.company_id AND b.is_default=1
SET s.branch_id=b.id,s.catalog_key=s.id WHERE s.branch_id IS NULL;

-- Preserve the existing catalog in every branch, including inactive services.
INSERT INTO services(company_id,branch_id,catalog_key,title,price,is_active)
SELECT s.company_id,b.id,s.catalog_key,s.title,s.price,s.is_active
FROM services s JOIN branches root ON root.id=s.branch_id AND root.company_id=s.company_id AND root.is_default=1
JOIN branches b ON b.company_id=s.company_id AND b.id<>root.id;

-- Copy the complete effective-date history so backdated quotations stay consistent.
INSERT INTO service_rate_versions(company_id,service_id,effective_from,service_title,rate,changed_by,reason,recorded_at)
SELECT r.company_id,copy.id,r.effective_from,r.service_title,r.rate,r.changed_by,r.reason,r.recorded_at
FROM service_rate_versions r
JOIN services original ON original.id=r.service_id AND original.company_id=r.company_id
JOIN branches root ON root.id=original.branch_id AND root.company_id=original.company_id AND root.is_default=1
JOIN services copy ON copy.company_id=original.company_id AND copy.catalog_key=original.catalog_key AND copy.branch_id<>root.id;

ALTER TABLE services MODIFY branch_id BIGINT UNSIGNED NOT NULL;

-- MySQL cannot change branch_id to NOT NULL while its foreign key is active.
ALTER TABLE services ADD CONSTRAINT fk_service_branch FOREIGN KEY (branch_id,company_id)
  REFERENCES branches(id,company_id) ON DELETE RESTRICT;
