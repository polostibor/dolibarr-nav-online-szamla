-- Webshop összekötő: run and error log (admin page "Napló"). level: info, warning, error.
CREATE TABLE llx_webshopsync_log (
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	shop           integer DEFAULT 1 NOT NULL,
	run_id         varchar(32) NULL,
	job            varchar(32) NOT NULL,
	level          varchar(16) DEFAULT 'info' NOT NULL,
	remote_id      varchar(64) NULL,
	element        varchar(32) NULL,
	fk_object      integer NULL,
	message        text NULL,
	datec          datetime NOT NULL
) ENGINE=innodb;
