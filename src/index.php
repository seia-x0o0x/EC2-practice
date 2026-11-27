<?php
session_start();

// ゲームの初期化・リセット処理
if (!isset($_SESSION['current_card']) || isset($_POST['reset'])) {
    $_SESSION['current_card'] = rand(1, 13);
    $_SESSION['score'] = 0;
    $_SESSION['streak'] = 0;
    $_SESSION['message'] = '次のカードは現在のカードより「HIGH（大きい）」か「LOW（小さい）」か予想してください！';
    $_SESSION['last_card'] = null;
}

// トランプの表示用変換（1→A, 11→J, 12→Q, 13→K）
function formatCard($num) {
    $map = [1 => 'A', 11 => 'J', 12 => 'Q', 13 => 'K'];
    return $map[$num] ?? (string)$num;
}

// 予想ボタンが押された時の判定処理
if (isset($_POST['guess'])) {
    $guess = $_POST['guess']; // 'high' または 'low'
    $prev = $_SESSION['current_card'];
    $next = rand(1, 13);

    $_SESSION['last_card'] = $prev;
    $_SESSION['current_card'] = $next;

    if ($next === $prev) {
        $_SESSION['message'] = "引き分け（DRAW）！同じ数字（" . formatCard($next) . "）が出ました。連勝はキープ！";
    } elseif (($guess === 'high' && $next > $prev) || ($guess === 'low' && $next < $prev)) {
        $_SESSION['score'] += 100;
        $_SESSION['streak'] += 1;
        $_SESSION['message'] = "正解（WIN）！ " . formatCard($prev) . " → " . formatCard($next) . "（+100pt）";
    } else {
        $_SESSION['message'] = "残念（LOSE）… " . formatCard($prev) . " → " . formatCard($next) . "（連勝ストップ）";
        $_SESSION['streak'] = 0;
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>High & Low ゲーム</title>
    <style>
        body {
            font-family: sans-serif;
            background-color: #1b5e20;
            color: #fff;
            text-align: center;
            padding: 40px 20px;
            margin: 0;
        }
        .container {
            max-width: 420px;
            margin: 0 auto;
            background: rgba(0, 0, 0, 0.35);
            padding: 30px;
            border-radius: 16px;
            box-shadow: 0 8px 20px rgba(0,0,0,0.4);
        }
        .stats {
            display: flex;
            justify-content: space-around;
            font-size: 1.1rem;
            margin-bottom: 20px;
            background: rgba(255,255,255,0.1);
            padding: 10px;
            border-radius: 8px;
        }
        .card {
            width: 130px;
            height: 180px;
            background: #fff;
            color: #222;
            border-radius: 12px;
            margin: 20px auto;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 4rem;
            font-weight: bold;
            box-shadow: 0 6px 15px rgba(0,0,0,0.5);
        }
        .message {
            min-height: 48px;
            margin: 20px 0;
            font-size: 1.05rem;
            line-height: 1.5;
        }
        .buttons {
            display: flex;
            gap: 15px;
            justify-content: center;
        }
        button {
            padding: 14px 28px;
            font-size: 1.1rem;
            font-weight: bold;
            border: none;
            border-radius: 8px;
            cursor: pointer;
            transition: transform 0.1s;
        }
        button:active { transform: scale(0.96); }
        .btn-high { background-color: #e53935; color: #fff; }
        .btn-low { background-color: #1e88e5; color: #fff; }
        .btn-reset {
            margin-top: 25px;
            background-color: transparent;
            color: #ccc;
            border: 1px solid #ccc;
            padding: 8px 16px;
            font-size: 0.9rem;
        }
    </style>
</head>
<body>
    <div class="container">
        <h1>HIGH & LOW</h1>
        <div class="stats">
            <div>スコア: <strong><?= $_SESSION['score'] ?></strong> pt</div>
            <div>連勝: <strong><?= $_SESSION['streak'] ?></strong> 連勝</div>
        </div>

        <div class="card">
            <?= formatCard($_SESSION['current_card']) ?>
        </div>

        <div class="message">
            <?= htmlspecialchars($_SESSION['message'], ENT_QUOTES, 'UTF-8') ?>
        </div>

        <form method="post">
            <div class="buttons">
                <button type="submit" name="guess" value="high" class="btn-high">▲ HIGH</button>
                <button type="submit" name="guess" value="low" class="btn-low">▼ LOW</button>
            </div>
            <button type="submit" name="reset" value="1" class="btn-reset">スコアをリセット</button>
        </form>
    </div>
</body>
</html>