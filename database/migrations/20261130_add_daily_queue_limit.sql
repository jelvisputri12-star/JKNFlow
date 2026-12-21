-- Menambahkan kapasitas antrean harian opsional pada setiap layanan.
-- NULL berarti layanan tetap tidak memiliki batas.
ALTER TABLE services
    ADD COLUMN daily_queue_limit INT UNSIGNED NULL DEFAULT NULL
    AFTER description;
