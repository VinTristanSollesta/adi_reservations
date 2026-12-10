ALTER TABLE reservations
    ADD COLUMN status ENUM('confirmed', 'cancelled') NOT NULL DEFAULT 'confirmed' AFTER quantity,
    ADD INDEX idx_reservations_status_date (status, reservation_date);
