-- v9: customer item numbers of products (llx_navonline_custref, see llx_navonline_custref.sql)
CREATE TABLE IF NOT EXISTS llx_navonline_custref (
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	fk_product     integer NOT NULL,
	fk_soc         integer NOT NULL,
	ref_customer   varchar(128) NOT NULL,
	fk_user        integer NULL,
	datec          datetime NULL,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
