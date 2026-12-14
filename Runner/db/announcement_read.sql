-- Runya: tracks which runner has read which announcement
-- (announcements reach runners through Runner/notifications.php).
-- Run once on the solrunnerdb database. Safe to run again.
-- Note: the Notifications page also creates this table automatically if it is missing.

USE solrunnerdb;

CREATE TABLE IF NOT EXISTS announcement_read (
    announcement_id INT NOT NULL,
    user_id         INT NOT NULL,
    read_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (announcement_id, user_id),
    FOREIGN KEY (announcement_id) REFERENCES announcement(announcement_id) ON DELETE CASCADE ON UPDATE CASCADE,
    FOREIGN KEY (user_id)         REFERENCES `user`(user_id)               ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_0900_ai_ci;
