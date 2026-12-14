-- Course map photo + description for events (shown in "Route & aid stations" on the event page).
-- Import once in phpMyAdmin (select the runya database first). Safe to run only once.
ALTER TABLE marathon
    ADD COLUMN route_image       VARCHAR(255) DEFAULT NULL AFTER route_km,
    ADD COLUMN route_description TEXT         DEFAULT NULL AFTER route_image;
