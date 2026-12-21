-- Jam operasional berlaku setiap hari untuk simulasi ini.
-- Kedua nilai NULL berarti layanan tidak dibatasi waktu pendaftarannya.
ALTER TABLE services
    ADD COLUMN opening_time TIME NULL DEFAULT NULL AFTER daily_queue_limit,
    ADD COLUMN closing_time TIME NULL DEFAULT NULL AFTER opening_time;
