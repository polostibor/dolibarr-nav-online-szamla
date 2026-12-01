ALTER TABLE llx_webshopsync_link ADD UNIQUE INDEX uk_webshopsync_link (entity, shop, objtype, remote_id);
ALTER TABLE llx_webshopsync_link ADD INDEX idx_webshopsync_link_object (element, fk_object);
