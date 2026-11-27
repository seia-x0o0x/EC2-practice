<?php
$host = 'db'; // docker-compose.ymlのサービス名
$dbname = 'testdb';
$user = 'appuser';
$pass = 'apppassword';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass);
    echo "<h1>PHP + MariaDB 接続成功！</h1>";
    echo "<p>EC2上のDockerコンテナで正常に動作しています。</p>";
} catch (PDOException $e) {
    echo "<h1>接続エラー</h1>";
    echo "<p>" . htmlspecialchars($e->getMessage()) . "</p>";
}