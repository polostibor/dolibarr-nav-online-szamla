ALTER TABLE llx_navonline_custref ADD UNIQUE INDEX uk_navonline_custref (entity, fk_product, fk_soc);
ALTER TABLE llx_navonline_custref ADD INDEX idx_navonline_custref_soc (fk_soc);
