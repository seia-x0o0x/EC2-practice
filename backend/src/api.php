<?php
// CORS許可（フロントエンドのポート80からバックエンドのポート8080への通信を許可）
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

$host = 'db';
$dbname = 'testdb';
$user = 'appuser';
$pass = 'apppassword';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);

    // テーブル自動作成
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS highlow_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            player_name VARCHAR(50) NOT NULL,
            score INT NOT NULL,
            streak INT NOT NULL,
            prev_card VARCHAR(10) NOT NULL,
            guess VARCHAR(10) NOT NULL,
            next_card VARCHAR(10) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        )
    ");

    // POST時：敗北記録をDBに保存
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $input = json_decode(file_get_contents('php://input'), true);
        if (is_array($input)) {
            $playerName = mb_substr(trim($input['player_name'] ?? 'ゲスト') ?: 'ゲスト', 0, 20);
            $score = (int)($input['score'] ?? 0);
            $streak = (int)($input['streak'] ?? 0);
            $prevCard = mb_substr((string)($input['prev_card'] ?? ''), 0, 10);
            $guess = ($input['guess'] ?? '') === 'HIGH' ? 'HIGH' : 'LOW';
            $nextCard = mb_substr((string)($input['next_card'] ?? ''), 0, 10);

            if ($prevCard !== '' && $nextCard !== '') {
                $stmt = $pdo->prepare("
                    INSERT INTO highlow_logs (player_name, score, streak, prev_card, guess, next_card)
                    VALUES (?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$playerName, $score, $streak, $prevCard, $guess, $nextCard]);
            }
        }
    }

    // 1. 個人別 最大連勝ランキング TOP5
    $ranking = $pdo->query("
        SELECT player_name, MAX(streak) AS max_streak, MAX(score) AS max_score
        FROM highlow_logs
        GROUP BY player_name
        ORDER BY max_streak DESC, max_score DESC
        LIMIT 5
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 2. 直近の敗北ログ 最新8件
    $losses = $pdo->query("
        SELECT player_name, streak, prev_card, guess, next_card, created_at
        FROM highlow_logs
        ORDER BY id DESC
        LIMIT 8
    ")->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'status' => 'ok',
        'ranking' => $ranking,
        'losses' => $losses
    ], JSON_UNESCAPED_UNICODE);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}