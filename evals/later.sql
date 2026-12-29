-- Work done after the change: it must survive the undo. Run on the trial and on the fresh copy.
UPDATE customers SET name = 'Renamed later' WHERE id = 7;
INSERT INTO orders (id, customer_id, number, total) VALUES (9001, 8, 'LATER-1', 99.00);
INSERT INTO visits (id, customer_id, page) VALUES (9001, 8, '/later');
