<?php
// =====================================================
// 取扱店・販促物申込フォーム共通の自動投稿ボット遮断（2026-12-11）
// =====================================================
// 新規取扱店（dealer_apply.php）・販促物申込（market_apply.php）は国内の木材市場・
// 販売店さま向け。2026-12-11、ランダム英字（vBlcHJstUfboNHaHnqy 等）・日本語ゼロの
// 投稿が通り、当社サーバーから第三者の Gmail へ「受け付けました」控えメールまで
// 送ってしまった（送信者評価が下がり、本物の問い合わせが迷惑メールに落ちる原因になる）。
// ボットと判定したら メールは一切送らず、公開領域外にログだけ残して完了画面へ飛ばす。

function hayazai_form_is_bot(array $post, string $name, string $all_text): array {
    // 1) ハニーポット（人には見えない欄）に入力あり
    if (!empty($post['website'])) return [true, 'ハニーポット入力あり'];

    $js_ok = (($post['hp_token'] ?? '') === 'ok');
    $has_japanese = (bool)preg_match('/[ぁ-んァ-ヶ一-龥]/u', $all_text);
    $n = preg_replace('/\s+/u', '', $name);
    // 小文字だけの8文字以上 or 途中に大文字が3つ以上混ざる10文字以上の英字列＝ランダム名
    $gibberish = (bool)preg_match('/^[a-z]{8,30}$/', $n)
        || (preg_match('/^[A-Za-z]{10,30}$/', $n) && preg_match_all('/[A-Z]/', substr($n, 1)) >= 3);

    // 2) 日本語が一文字も無い（国内の市場・販売店さまの申込ではあり得ない。所在地は必須欄）
    if (!$has_japanese) return [true, '日本語なし' . ($js_ok ? '' : '・JS未実行')];
    // 3) ランダム英字名かつJS未実行
    if ($gibberish && !$js_ok) return [true, 'ランダム英字名・JS未実行'];
    return [false, ''];
}

function hayazai_form_log_blocked(string $form, string $reason, string $body): void {
    $logDir = dirname(__DIR__) . '/blocked_contacts';
    if (!is_dir($logDir)) @mkdir($logDir, 0705, true);
    $line = str_repeat('-', 60) . "\n"
        . '日時：' . date('Y-m-d H:i:s') . "\n"
        . 'IP：' . ($_SERVER['REMOTE_ADDR'] ?? '') . "\n"
        . "フォーム：{$form}\n理由：{$reason}\n"
        . $body . "\n";
    @file_put_contents($logDir . '/' . date('Y-m') . '.log', $line, FILE_APPEND | LOCK_EX);
}
