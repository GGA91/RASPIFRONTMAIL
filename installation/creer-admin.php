<?php
declare(strict_types=1);
[$mail,$password] = file($argv[1], FILE_IGNORE_NEW_LINES);
if (!filter_var($mail,FILTER_VALIDATE_EMAIL) || strlen($password)<24) { throw new RuntimeException('Parametres admin invalides'); }
$db = new PDO('mysql:host=localhost;dbname=frontmail_db;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("SET time_zone = '+00:00'");
$q=$db->prepare("INSERT INTO utilisateurs (email,mot_de_passe,nom,role,actif,version_session,langue) VALUES (?,?,'Administrateur','administrateur',1,1,NULL)");
$q->execute([$mail,password_hash($password,PASSWORD_DEFAULT)]);
