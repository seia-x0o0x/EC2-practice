type Suit = '♠' | '♥' | '♦' | '♣';
type Guess = 'HIGH' | 'LOW';

interface Card {
  suit: Suit;
  num: number; // 1〜13
}

interface RankingRow {
  player_name: string;
  max_streak: number;
  max_score: number;
}

interface LossLog {
  player_name: string;
  streak: number;
  prev_card: string;
  guess: Guess;
  next_card: string;
  created_at: string;
}

interface ApiResponse {
  status: string;
  ranking: RankingRow[];
  losses: LossLog[];
}

// ブラウザのアクセス先ホストに合わせてPHP API（ポート8080）のURLを自動生成
const API_URL = `${window.location.protocol}//${window.location.hostname}:8080/api.php`;

class HighLowGame {
  private deck: Card[] = [];
  private currentCard!: Card;
  private score = 0;
  private streak = 0;
  private playerName = 'ゲスト';
  private message = '次のカードは「HIGH」か「LOW」か予想してください！';
  private ranking: RankingRow[] = [];
  private losses: LossLog[] = [];
  private isSubmitting = false;

  constructor(private root: HTMLElement) {
    this.injectStyles();
    this.resetGameState();
    this.render();
    this.fetchRecords();
  }

  // 52枚のデッキ生成＆フィッシャー・イェーツ法でシャッフル
  private createShuffledDeck(): Card[] {
    const suits: Suit[] = ['♠', '♥', '♦', '♣'];
    const deck: Card[] = [];
    for (const suit of suits) {
      for (let num = 1; num <= 13; num++) {
        deck.push({ suit, num });
      }
    }
    for (let i = deck.length - 1; i > 0; i--) {
      const j = Math.floor(Math.random() * (i + 1));
      [deck[i], deck[j]] = [deck[j], deck[i]];
    }
    return deck;
  }

  private formatNum(num: number): string {
    const map: Record<number, string> = { 1: 'A', 11: 'J', 12: 'Q', 13: 'K' };
    return map[num] ?? String(num);
  }

  private formatCardText(card: Card): string {
    return `${card.suit}${this.formatNum(card.num)}`;
  }

  private isRedSuit(suit: Suit): boolean {
    return suit === '♥' || suit === '♦';
  }

  private resetGameState(customMessage?: string): void {
    this.deck = this.createShuffledDeck();
    this.currentCard = this.deck.pop()!;
    this.score = 0;
    this.streak = 0;
    this.message = customMessage ?? '次のカードは「HIGH」か「LOW」か予想してください！';
  }

  // 残り山札から理論上の最適解と勝率を計算
  private analyzeProbabilities() {
    const calcDeck = this.deck.length === 0 ? this.createShuffledDeck() : this.deck;
    const total = calcDeck.length;

    let highCount = 0;
    let lowCount = 0;
    let drawCount = 0;

    for (const c of calcDeck) {
      if (c.num > this.currentCard.num) highCount++;
      else if (c.num < this.currentCard.num) lowCount++;
      else drawCount++;
    }

    const highProb = ((highCount / total) * 100).toFixed(1);
    const lowProb = ((lowCount / total) * 100).toFixed(1);
    const drawProb = ((drawCount / total) * 100).toFixed(1);

    let bestChoice: 'HIGH' | 'LOW' | 'EVEN' = 'EVEN';
    let bestLabel = `⚖ どちらでも同じ期待値（各 ${highProb}%）`;
    let bestClass = 'opt-even';

    if (highCount > lowCount) {
      bestChoice = 'HIGH';
      bestLabel = `▲ HIGH が最適（勝率 ${highProb}%）`;
      bestClass = 'opt-high';
    } else if (lowCount > highCount) {
      bestChoice = 'LOW';
      bestLabel = `▼ LOW が最適（勝率 ${lowProb}%）`;
      bestClass = 'opt-low';
    }

    return {
      total,
      highCount,
      lowCount,
      drawCount,
      highProb,
      lowProb,
      drawProb,
      bestChoice,
      bestLabel,
      bestClass,
    };
  }

  // 予想ボタン押下時のゲーム進行処理
  private async handleGuess(guess: Guess): Promise<void> {
    if (this.isSubmitting) return;

    const prevCard = this.currentCard;
    let reshuffledNote = '';

    if (this.deck.length === 0) {
      this.deck = this.createShuffledDeck();
      reshuffledNote = '（※山札52枚を引き切ったため新しいデッキを補充しました！）';
    }

    const nextCard = this.deck.pop()!;
    const prevText = this.formatCardText(prevCard);
    const nextText = this.formatCardText(nextCard);

    if (nextCard.num === prevCard.num) {
      this.currentCard = nextCard;
      this.message = `引き分け（DRAW）！ ${prevText} → ${nextText}（同じ数字のため連勝キープ）${reshuffledNote}`;
      this.render();
      return;
    }

    const isWin =
      (guess === 'HIGH' && nextCard.num > prevCard.num) ||
      (guess === 'LOW' && nextCard.num < prevCard.num);

    if (isWin) {
      this.currentCard = nextCard;
      this.score += 100;
      this.streak += 1;
      this.message = `正解（WIN）！ ${prevText} → ${nextText}（+100pt）${reshuffledNote}`;
      this.render();
    } else {
      // 敗北時：PHP API経由でMariaDBへ記録を送信し、山札をリセット
      const finalStreak = this.streak;
      const finalScore = this.score;
      const loseMsg = `敗北（LOSE）… ${prevText} に対して「${guess}」を選択し、${nextText} が出ました。（記録: ${finalStreak}連勝 / 山札リセット）`;

      this.resetGameState(loseMsg);
      this.render();

      await this.saveLossRecord({
        player_name: this.playerName,
        score: finalScore,
        streak: finalStreak,
        prev_card: prevText,
        guess,
        next_card: nextText,
      });
    }
  }

  // PHP API からランキングと敗北履歴を取得
  private async fetchRecords(): Promise<void> {
    try {
      const res = await fetch(API_URL);
      const data: ApiResponse = await res.json();
      if (data.status === 'ok') {
        this.ranking = data.ranking;
        this.losses = data.losses;
        this.render();
      }
    } catch (err) {
      console.error('API取得エラー:', err);
    }
  }

  // PHP API へ敗北ログをPOST送信
  private async saveLossRecord(payload: {
    player_name: string;
    score: number;
    streak: number;
    prev_card: string;
    guess: Guess;
    next_card: string;
  }): Promise<void> {
    this.isSubmitting = true;
    try {
      const res = await fetch(API_URL, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload),
      });
      const data: ApiResponse = await res.json();
      if (data.status === 'ok') {
        this.ranking = data.ranking;
        this.losses = data.losses;
      }
    } catch (err) {
      console.error('API保存エラー:', err);
    } finally {
      this.isSubmitting = false;
      this.render();
    }
  }

  private escapeHtml(str: string): string {
    return str
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  private render(): void {
    const prob = this.analyzeProbabilities();
    const cardColorClass = this.isRedSuit(this.currentCard.suit) ? 'red-card' : 'black-card';
    const displayNum = this.formatNum(this.currentCard.num);

    const rankingHtml =
      this.ranking.length === 0
        ? `<p class="empty-note">まだ記録がありません</p>`
        : `<table>
            <tr><th>順位</th><th>プレイヤー名</th><th>自己ベスト連勝</th><th>最高スコア</th></tr>
            ${this.ranking
              .map(
                (r, idx) => `
              <tr>
                <td>${idx + 1}位</td>
                <td>${this.escapeHtml(r.player_name)}</td>
                <td><strong>${r.max_streak}</strong> 連勝</td>
                <td>${r.max_score} pt</td>
              </tr>`
              )
              .join('')}
          </table>`;

    const lossesHtml =
      this.losses.length === 0
        ? `<p class="empty-note">まだ敗北履歴がありません</p>`
        : `<table>
            <tr><th>名前</th><th>連勝</th><th>場札 → 選択 → 結果</th></tr>
            ${this.losses
              .map(
                (l) => `
              <tr>
                <td>${this.escapeHtml(l.player_name)}</td>
                <td>${l.streak}連勝</td>
                <td>
                  <strong>${this.escapeHtml(l.prev_card)}</strong> に対して
                  <span class="${l.guess === 'HIGH' ? 'badge-high' : 'badge-low'}">${l.guess}</span>
                  を選び <strong>${this.escapeHtml(l.next_card)}</strong> で敗北
                </td>
              </tr>`
              )
              .join('')}
          </table>`;

    this.root.innerHTML = `
      <div class="container">
        <h1>HIGH & LOW <span class="ts-badge">TypeScript</span></h1>

        <div class="player-box">
          プレイヤー名:
          <input type="text" id="player-input" value="${this.escapeHtml(this.playerName)}" maxlength="20" />
          <button type="button" id="btn-name">変更</button>
        </div>

        <div class="stats">
          <div>連勝: <strong>${this.streak}</strong> 連勝</div>
          <div>スコア: <strong>${this.score}</strong> pt</div>
          <div>残り山札: <strong>${this.deck.length}</strong> / 52枚</div>
        </div>

        <div class="card ${cardColorClass}">
          <div class="card-suit">${this.currentCard.suit}</div>
          <div class="card-num">${displayNum}</div>
        </div>

        <div class="advisor-box">
          <div class="advisor-title">📊 残り山札カウンティング分析（全 ${prob.total} 枚中）</div>
          <div class="advisor-recommend ${prob.bestClass}">${prob.bestLabel}</div>
          <div class="prob-details">
            <div>HIGH勝ち: <strong>${prob.highCount}枚</strong> (${prob.highProb}%)</div>
            <div>LOW勝ち: <strong>${prob.lowCount}枚</strong> (${prob.lowProb}%)</div>
            <div>引き分け: <strong>${prob.drawCount}枚</strong> (${prob.drawProb}%)</div>
          </div>
        </div>

        <div class="message">${this.escapeHtml(this.message)}</div>

        <div class="buttons">
          <button type="button" id="btn-high" class="btn-high ${prob.bestChoice === 'HIGH' ? 'btn-recommended' : ''}">▲ HIGH</button>
          <button type="button" id="btn-low" class="btn-low ${prob.bestChoice === 'LOW' ? 'btn-recommended' : ''}">▼ LOW</button>
        </div>

        <div class="section-box">
          <h2>🏆 個人別 最大連勝ランキング TOP5</h2>
          ${rankingHtml}
        </div>

        <div class="section-box">
          <h2>📋 直近の敗北ログ（決まり手履歴）</h2>
          ${lossesHtml}
        </div>
      </div>
    `;

    // イベントリスナーの登録
    document.getElementById('btn-high')?.addEventListener('click', () => this.handleGuess('HIGH'));
    document.getElementById('btn-low')?.addEventListener('click', () => this.handleGuess('LOW'));
    document.getElementById('btn-name')?.addEventListener('click', () => {
      const input = document.getElementById('player-input') as HTMLInputElement | null;
      const val = input?.value.trim();
      if (val) {
        this.playerName = val;
        this.render();
      }
    });
  }

  private injectStyles(): void {
    const style = document.createElement('style');
    style.textContent = `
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
      .ts-badge {
        font-size: 0.85rem;
        background: #3178c6;
        padding: 3px 8px;
        border-radius: 6px;
        vertical-align: middle;
      }
      .player-box { margin-bottom: 15px; }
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
      .empty-note { font-size: 0.85rem; color: #ccc; }
    `;
    document.head.appendChild(style);
  }
}

const appRoot = document.getElementById('app');
if (appRoot) {
  new HighLowGame(appRoot);
}