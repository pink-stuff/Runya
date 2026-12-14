<?php
// Database connection settings - change these for your own server.
const host     = 'localhost';
const dbname   = 'solrunnerdb';
const user     = 'user';
const password = 'User1234';
const charset  = 'utf8mb4';

function getDbConnection(): PDO
{
    static $pdo = null;

    if ($pdo === null) {
        $dsn = 'mysql:host=' . host . ';dbname=' . dbname . ';charset=' . charset;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        $pdo = new PDO($dsn, user, password, $options);
        // keep NOW()/CURDATE() in the same timezone as PHP (event times are stored as Philippine local time)
        $pdo->exec("SET time_zone = '+08:00'");
    }

    return $pdo;
}
