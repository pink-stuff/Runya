-- Finisher certificates uploaded by organizers (the app also creates this table automatically if it is missing).
CREATE TABLE IF NOT EXISTS finisher_certificate (
    registration_id INT NOT NULL PRIMARY KEY,
    file_path       VARCHAR(255) NOT NULL,
    file_type       VARCHAR(10)  NOT NULL,
    original_name   VARCHAR(150) DEFAULT NULL,
    uploaded_by     INT DEFAULT NULL,
    uploaded_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
