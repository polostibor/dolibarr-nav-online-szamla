-- v8: bank import - second Dolibarr bank line of an entry: the exchange difference of a settlement whose bank amount
-- differs from the HUF value of the invoice (card payment of a foreign currency invoice)
ALTER TABLE llx_navonline_bankimport ADD COLUMN fk_bank_diff integer NULL AFTER fk_bank;
