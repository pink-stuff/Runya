<?php
// Same database as the Runner portal (solrunnerdb). Keep these in sync with Runner/includes/db.php.
const host     = 'localhost';
const dbname   = 'solrunnerdb';
const user     = 'user';
const password = 'User1234';
const charset  = 'utf8mb4';

function getDbConnection(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('mysql:host=' . host . ';dbname=' . dbname . ';charset=' . charset, user, password, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET time_zone = '+08:00'");
    }
    return $pdo;
}
