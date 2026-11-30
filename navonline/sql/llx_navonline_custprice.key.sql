ALTER TABLE llx_navonline_custprice ADD UNIQUE INDEX uk_navonline_custprice (entity, fk_product, fk_soc);
ALTER TABLE llx_navonline_custprice ADD INDEX idx_navonline_custprice_soc (fk_soc);
