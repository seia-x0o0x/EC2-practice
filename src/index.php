<?php
session_start();

// MariaDB 接続設定
$host = 'db';
$dbname = 'testdb';
$user = 'appuser';
$pass = 'apppassword';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);

    // 連勝記録＆敗北時の詳細ログ用テーブルを自動作成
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
} catch (PDOException $e) {
    die("データベース接続エラー: " . htmlspecialchars($e->getMessage()));
}

// 52枚のトランプデッキを生成・シャッフルする関数
function createShuffledDeck() {
    $suits = ['♠', '♥', '♦', '♣'];
    $deck = [];
    foreach ($suits as $suit) {
        for ($num = 1; $num <= 13; $num++) {
            $deck[] = ['suit' => $suit, 'num' => $num];
        }
    }
    shuffle($deck);
    return $deck;
}

// カードを表示用文字列に変換（例: ♠A, ♥10, ♦K）
function formatCardText($card) {
    $map = [1 => 'A', 11 => 'J', 12 => 'Q', 13 => 'K'];
    $numStr = $map[$card['num']] ?? (string)$card['num'];
    return $card['suit'] . $numStr;
}

// 赤色のスート判定
function isRedSuit($suit) {
    return in_array($suit, ['♥', '♦'], true);
}

// ゲームの初期化処理（山札リセット＆1枚ドロー）
function initGame(&$session, $msg = '次のカードは「HIGH」か「LOW」か予想してください！') {
    $session['deck'] = createShuffledDeck();
    $session['current_card'] = array_pop($session['deck']);
    $session['score'] = 0;
    $session['streak'] = 0;
    $session['message'] = $msg;
}

// 初回アクセスまたはリセットボタン押下時
if (!isset($_SESSION['deck']) || !isset($_SESSION['current_card']) || isset($_POST['reset'])) {
    initGame($_SESSION);
}

// プレイヤー名の変更処理
if (isset($_POST['player_name']) && trim($_POST['player_name']) !== '') {
    $_SESSION['player_name'] = mb_substr(trim($_POST['player_name']), 0, 20);
}
if (!isset($_SESSION['player_name'])) {
    $_SESSION['player_name'] = 'ゲスト';
}

// 予想ボタン（HIGH / LOW）が押された時の判定処理
if (isset($_POST['guess'])) {
    $guess = $_POST['guess']; // 'HIGH' または 'LOW'
    $prevCard = $_SESSION['current_card'];

    // 山札が0枚になっていたら、現在の連勝を維持したまま新しい1セット（52枚）を補充
    $reshuffledNote = '';
    if (empty($_SESSION['deck'])) {
        $_SESSION['deck'] = createShuffledDeck();
        $reshuffledNote = '（※山札52枚を引き切ったため新しいデッキを補充しました！）';
    }

    $nextCard = array_pop($_SESSION['deck']);
    $prevText = formatCardText($prevCard);
    $nextText = formatCardText($nextCard);

    if ($nextCard['num'] === $prevCard['num']) {
        $_SESSION['current_card'] = $nextCard;
        $_SESSION['message'] = "引き分け（DRAW）！ {$prevText} → {$nextText}（同じ数字のため連勝キープ）" . $reshuffledNote;
    } elseif (($guess === 'HIGH' && $nextCard['num'] > $prevCard['num']) || ($guess === 'LOW' && $nextCard['num'] < $prevCard['num'])) {
        $_SESSION['current_card'] = $nextCard;
        $_SESSION['score'] += 100;
        $_SESSION['streak'] += 1;
        $_SESSION['message'] = "正解（WIN）！ {$prevText} → {$nextText}（+100pt）" . $reshuffledNote;
    } else {
        $finalStreak = $_SESSION['streak'];
        $finalScore = $_SESSION['score'];

        $stmt = $pdo->prepare("
            INSERT INTO highlow_logs (player_name, score, streak, prev_card, guess, next_card)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_SESSION['player_name'],
            $finalScore,
            $finalStreak,
            $prevText,
            $guess,
            $nextText
        ]);

        $loseMsg = "敗北（LOSE）… {$prevText} に対して「{$guess}」を選択し、{$nextText} が出ました。（記録: {$finalStreak}連勝 / 山札リセット）";
        initGame($_SESSION, $loseMsg);
    }
}

// ==========================================
// 残り山札から理論上の最適選択（確率）を計算
// ==========================================
$curCard = $_SESSION['current_card'];
$remainingDeck = $_SESSION['deck'];
// もし残り0枚なら、次の1枚は「新しい52枚デッキ」から引かれるため52枚を対象に計算
$calcDeck = empty($remainingDeck) ? createShuffledDeck() : $remainingDeck;
$totalRemaining = count($calcDeck);

$highCount = 0;
$lowCount = 0;
$drawCount = 0;

foreach ($calcDeck as $c) {
    if ($c['num'] > $curCard['num']) {
        $highCount++;
    } elseif ($c['num'] < $curCard['num']) {
        $lowCount++;
    } else {
        $drawCount++;
    }
}

$highProb = round(($highCount / $totalRemaining) * 100, 1);
$lowProb  = round(($lowCount / $totalRemaining) * 100, 1);
$drawProb = round(($drawCount / $totalRemaining) * 100, 1);

if ($highCount > $lowCount) {
    $bestChoice = 'HIGH';
    $bestLabel = "▲ HIGH が最適（勝率 {$highProb}%）";
    $bestClass = 'opt-high';
} elseif ($lowCount > $highCount) {
    $bestChoice = 'LOW';
    $bestLabel = "▼ LOW が最適（勝率 {$lowProb}%）";
    $bestClass = 'opt-low';
} else {
    $bestChoice = 'EVEN';
    $bestLabel = "⚖ どちらでも同じ期待値（各 {$highProb}%）";
    $bestClass = 'opt-even';
}

// 1. 個人別 最大連勝記録ランキング TOP5 を取得
$personalRanking = $pdo->query("
    SELECT player_name, MAX(streak) AS max_streak, MAX(score) AS max_score
    FROM highlow_logs
    GROUP BY player_name
    ORDER BY max_streak DESC, max_score DESC
    LIMIT 5
")->fetchAll(PDO::FETCH_ASSOC);

// 2. 直近の敗北履歴 最新8件を取得
$recentLosses = $pdo->query("
    SELECT player_name, streak, prev_card, guess, next_card, created_at
    FROM highlow_logs
    ORDER BY id DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

$cardColorClass = isRedSuit($curCard['suit']) ? 'red-card' : 'black-card';
$map = [1 => 'A', 11 => 'J', 12 => 'Q', 13 => 'K'];
$displayNum = $map[$curCard['num']] ?? (string)$curCard['num'];
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>High & Low（カウンティング最適解ナビ付き）</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #1b5e20;
            color: #fff;
            text-align: center;
            padding: 25px 15px;
            margin: 0;
        }
        .container {
            max-width: 560px;
            margin: 0 auto;
            background: rgba(0, 0, 0, 0.45);
            padding: 25px;
            border-radius: 16px;
            box-shadow: 0 8px 20px rgba(0,0,0,0.4);
        }
        .player-box {
            margin-bottom: 15px;
        }
        .player-box input {
            padding: 6px 10px;
            border-radius: 6px;
            border: none;
            width: 140px;
        }
        .player-box button {
            padding: 6px 12px;
            font-size: 0.85rem;
            background: #4caf50;
            color: #fff;
        }
        .stats {
            display: flex;
            justify-content: space-around;
            font-size: 1rem;
            margin-bottom: 15px;
            background: rgba(255,255,255,0.12);
            padding: 10px;
            border-radius: 8px;
        }
        .card {
            width: 130px;
            height: 180px;
            background: #fff;
            border-radius: 12px;
            margin: 15px auto;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            box-shadow: 0 6px 15px rgba(0,0,0,0.5);
            user-select: none;
        }
        .red-card { color: #d32f2f; }
        .black-card { color: #212121; }
        .card-suit { font-size: 2.2rem; line-height: 1; }
        .card-num { font-size: 3.6rem; line-height: 1.1; }
        .advisor-box {
            background: rgba(255, 255, 255, 0.14);
            border: 1px solid rgba(255, 213, 79, 0.5);
            border-radius: 10px;
            padding: 12px;
            margin: 15px 0;
        }
        .advisor-title {
            font-size: 0.85rem;
            color: #ffd54f;
            margin-bottom: 6px;
            font-weight: bold;
        }
        .advisor-recommend {
            font-size: 1.15rem;
            font-weight: bold;
            padding: 6px 12px;
            border-radius: 6px;
            display: inline-block;
            margin-bottom: 8px;
        }
        .opt-high { background: #e53935; color: #fff; }
        .opt-low { background: #1e88e5; color: #fff; }
        .opt-even { background: #616161; color: #fff; }
        .prob-details {
            display: flex;
            justify-content: space-around;
            font-size: 0.85rem;
            color: #e0e0e0;
        }
        .message {
            min-height: 44px;
            margin: 12px 0;
            font-size: 0.95rem;
            line-height: 1.5;
            background: rgba(0,0,0,0.25);
            padding: 10px;
            border-radius: 8px;
        }
        .buttons {
            display: flex;
            gap: 15px;
            justify-content: center;
        }
        button {
            padding: 12px 28px;
            font-size: 1.05rem;
            font-weight: bold;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            transition: transform 0.1s, box-shadow 0.1s;
        }
        .btn-high { background-color: #e53935; color: #fff; }
        .btn-low { background-color: #1e88e5; color: #fff; }
        .btn-recommended {
            box-shadow: 0 0 0 3px #ffd54f;
            transform: scale(1.04);
        }
        .section-box {
            margin-top: 25px;
            background: rgba(255, 255, 255, 0.1);
            padding: 15px;
            border-radius: 10px;
        }
        .section-box h2 {
            font-size: 1.05rem;
            margin: 0 0 10px 0;
            color: #ffd54f;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.88rem;
        }
        th, td {
            padding: 7px 4px;
            border-bottom: 1px solid rgba(255,255,255,0.15);
            text-align: center;
        }
        th { color: #a5d6a7; }
        .badge-high { background: #e53935; padding: 2px 6px; border-radius: 4px; font-size: 0.8rem; }
        .badge-low { background: #1e88e5; padding: 2px 6px; border-radius: 4px; font-size: 0.8rem; }
    </style>
</head>
<body>
    <div class="container">
        <h1>HIGH & LOW</h1>

        <form method="post" class="player-box">
            プレイヤー名: <input type="text" name="player_name" value="<?= htmlspecialchars($_SESSION['player_name'], ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit">変更</button>
        </form>

        <div class="stats">
            <div>連勝: <strong><?= $_SESSION['streak'] ?></strong> 連勝</div>
            <div>スコア: <strong><?= $_SESSION['score'] ?></strong> pt</div>
            <div>残り山札: <strong><?= count($_SESSION['deck']) ?></strong> / 52枚</div>
        </div>

        <div class="card <?= $cardColorClass ?>">
            <div class="card-suit"><?= $curCard['suit'] ?></div>
            <div class="card-num"><?= $displayNum ?></div>
        </div>

        <!-- 理論上の最適解ナビゲーション -->
        <div class="advisor-box">
            <div class="advisor-title">📊 残り山札カウンティング分析（全 <?= $totalRemaining ?> 枚中）</div>
            <div class="advisor-recommend <?= $bestClass ?>">
                <?= $bestLabel ?>
            </div>
            <div class="prob-details">
                <div>HIGH勝ち: <strong><?= $highCount ?>枚</strong> (<?= $highProb ?>%)</div>
                <div>LOW勝ち: <strong><?= $lowCount ?>枚</strong> (<?= $lowProb ?>%)</div>
                <div>引き分け: <strong><?= $drawCount ?>枚</strong> (<?= $drawProb ?>%)</div>
            </div>
        </div>

        <div class="message">
            <?= htmlspecialchars($_SESSION['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>

        <form method="post">
            <div class="buttons">
                <button type="submit" name="guess" value="HIGH" class="btn-high <?= $bestChoice === 'HIGH' ? 'btn-recommended' : '' ?>">▲ HIGH</button>
                <button type="submit" name="guess" value="LOW" class="btn-low <?= $bestChoice === 'LOW' ? 'btn-recommended' : '' ?>">▼ LOW</button>
            </div>
        </form>

        <!-- 個人連勝記録ランキング -->
        <div class="section-box">
            <h2>🏆 個人別 最大連勝ランキング TOP5</h2>
            <?php if (empty($personalRanking)): ?>
                <p style="font-size:0.85rem; color:#ccc;">まだ記録がありません</p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>順位</th>
                        <th>プレイヤー名</th>
                        <th>自己ベスト連勝</th>
                        <th>最高スコア</th>
                    </tr>
                    <?php foreach ($personalRanking as $i => $row): ?>
                    <tr>
                        <td><?= $i + 1 ?>位</td>
                        <td><?= htmlspecialchars($row['player_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><strong><?= $row['max_streak'] ?></strong> 連勝</td>
                        <td><?= $row['max_score'] ?> pt</td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </div>

        <!-- 敗北時の決まり手履歴 -->
        <div class="section-box">
            <h2>📋 直近の敗北ログ（決まり手履歴）</h2>
            <?php if (empty($recentLosses)): ?>
                <p style="font-size:0.85rem; color:#ccc;">まだ敗北履歴がありません</p>
            <?php else: ?>
                <table>
                    <tr>
                        <th>名前</th>
                        <th>連勝</th>
                        <th>場札 → 選択 → 結果</th>
                    </tr>
                    <?php foreach ($recentLosses as $loss): ?>
                    <tr>
                        <td><?= htmlspecialchars($loss['player_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= $loss['streak'] ?>連勝</td>
                        <td>
                            <strong><?= htmlspecialchars($loss['prev_card']) ?></strong>
                            に対して
                            <span class="<?= $loss['guess'] === 'HIGH' ? 'badge-high' : 'badge-low' ?>">
                                <?= htmlspecialchars($loss['guess']) ?>
                            </span>
                            を選び <strong><?= htmlspecialchars($loss['next_card']) ?></strong> で敗北
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </table>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>