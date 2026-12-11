<?php
// =====================================================================
//  林材木店 公式LINE Messaging API webhook
//  ① 見積もりウィザード（樹種→グレード→数量→納期→お届け先）
//  ② 施工写真キャンペーン受付（名前→メール→店舗→注文番号→施工箇所
//     →写真→ご感想→利用許諾同意）→ photo_uploads へ保存＋メール通知
//  ※「レビュー」という語は一切使わない（規約配慮：自社HP掲載用の写真募集）
//  公開リポジトリのため、シークレットは line/config.php（非コミット）に置く
// =====================================================================

mb_language('Japanese');
mb_internal_encoding('UTF-8');
header('Content-Type: application/json; charset=utf-8');

// --- 設定読み込み ---------------------------------------------------
$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    error_log('[line] config.php not found');
    echo json_encode(['error' => 'config missing']);
    exit;
}
$CONFIG = require $configPath;
$CHANNEL_SECRET = $CONFIG['channel_secret'] ?? '';
$ACCESS_TOKEN   = $CONFIG['channel_access_token'] ?? '';
$STAFF_EMAIL    = $CONFIG['staff_email'] ?? 'info@hayazai.com';
$FROM_EMAIL     = $CONFIG['from_email'] ?? 'info@hayazai.com';
$OPENAI_KEY     = $CONFIG['openai_api_key'] ?? '';
// 差出人は実在するアドレスを使う（存在しない noreply@ 名義はGmailでなりすまし扱いされ
// 迷惑メールに入るため 2026-08 に変更）
const CAMPAIGN_FROM = 'info@hayazai.com';
// 未返信キュー（人の返信が必要なメッセージを登録し、返信されるまで pending_cron.php が再通知）
require __DIR__ . '/pending_lib.php';

// --- 署名検証 -------------------------------------------------------
$body      = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_LINE_SIGNATURE'] ?? '';
$expected  = base64_encode(hash_hmac('sha256', $body, $CHANNEL_SECRET, true));
if (!$signature || !hash_equals($expected, $signature)) {
    http_response_code(401);
    error_log('[line] invalid signature');
    echo json_encode(['error' => 'invalid signature']);
    exit;
}

$payload = json_decode($body, true);
if (!isset($payload['events']) || !is_array($payload['events'])) {
    echo json_encode(['ok' => true]);
    exit;
}

// --- 自動応答スイッチ ------------------------------------------------
// 2026-08-22 施工写真ウィザードの不具合を受けて全停止 →
// 2026-09-02 見積もり・お問い合わせのみ再開（写真フローだけ停止のまま）。
// AUTO_REPLY_ENABLED=false にすると全停止（手動チャット運用）に戻せる。
const AUTO_REPLY_ENABLED = true;
// 施工写真キャンペーンの受付ウィザード。写真が保存できない不具合の調査が
// 済むまで false。true に戻すと LINE での写真受付が再開する。
const PHOTO_FLOW_ENABLED = false;
// 「お問い合わせ」に書かれた内容へ AI が一次回答するか。false にすると
// 「受け付けました。スタッフが返信します」だけを返す（人の返信は変わらず必要）。
const AI_ANSWER_ENABLED = true;
// 2026-12-09 簡易受付モード。ボタン選択式の見積もり・お問い合わせの質問（ウィザード）と
// AI一次回答を止め、「内容をまとめてこのトークに書いてください」と1回案内するだけにする。
// 12/8 田畑様が見積もりを3回やり直す等、ウィザードが使いにくかったため。
// 作り直して実機テストが済むまで true。false で従来のウィザードに戻る。
const SIMPLE_MODE = true;

// LINEプロフィールから表示名を取る（取れなければ「（名前不明）」）
function lineDisplayName(string $userId, string $token): string {
    if ($userId === '') return '（名前不明）';
    $ch = curl_init('https://api.line.me/v2/bot/profile/' . rawurlencode($userId));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token],
    ]);
    $res = curl_exec($ch);
    curl_close($ch);
    if ($res) {
        $p = json_decode($res, true);
        if (!empty($p['displayName'])) return $p['displayName'];
    }
    return '（名前不明）';
}

// 人の返信が必要なメッセージ（ウィザードに当たらない自由記述・友だち追加）を
// 会社メールへ通知する。自動応答が動いていても、担当者の見落としを防ぐため。
//   $needsReply=true なら未返信キューにも登録（返信されるまで pending_cron.php が再通知）。
//   件名の改行は必ず1行化する（9/3 の通知は件名に改行が入っていた）。
function notifyStaffOfManualMessage(string $userId, string $text, string $token, string $to, bool $needsReply = true, string $kind = 'message'): void {
    global $CHANNEL_SECRET;
    $name = lineDisplayName($userId, $token);
    if ($needsReply) {
        $rec = pendingAdd($userId, $name, $text, $kind);
        $subject = pendingSubject($rec, false);
        $body    = pendingMailBody($rec, $CHANNEL_SECRET, false);
    } else {
        $subject = '【公式LINE】' . mb_strimwidth($name . ' さん：' . preg_replace('/\s+/u', ' ', $text), 0, 40, '…');
        $body = $name . " さん：\n" . $text
              . "\n\n▼チャット画面\n" . pendingChatUrl($userId) . "\n";
    }
    @mb_send_mail($to, $subject, $body, 'From: ' . CAMPAIGN_FROM);
}

// 自動応答を全停止しているとき（AUTO_REPLY_ENABLED=false）の通知。1イベント1通・未返信キューにも登録
function notifyStaffOfIncoming(array $events, string $token, string $to): void {
    foreach ($events as $ev) {
        $evType = $ev['type'] ?? '';
        if ($evType !== 'message' && $evType !== 'follow') continue;
        $userId = $ev['source']['userId'] ?? '';
        if ($userId === '') continue;
        if ($evType === 'follow') {
            notifyStaffOfManualMessage($userId, '（友だち追加がありました）', $token, $to, false);
            continue;
        }
        $m = $ev['message'] ?? [];
        $mtype = $m['type'] ?? '';
        $labels = ['image' => '画像', 'video' => '動画', 'audio' => '音声', 'file' => 'ファイル', 'sticker' => 'スタンプ', 'location' => '位置情報'];
        $content = $mtype === 'text' ? ($m['text'] ?? '') : '［' . ($labels[$mtype] ?? $mtype) . 'が届きました］';
        if ($mtype === 'text' && isSmallTalk($content)) { pendingDone($userId); continue; }
        notifyStaffOfManualMessage($userId, $content, $token, $to, $mtype !== 'sticker');
    }
}

if (!AUTO_REPLY_ENABLED) {
    notifyStaffOfIncoming($payload['events'], $ACCESS_TOKEN, $STAFF_EMAIL);
    echo json_encode(['ok' => true, 'auto_reply' => 'disabled']);
    exit;
}

// --- マスタ定義 -----------------------------------------------------
const QUOTE_TRIGGERS = ['見積もり', '見積', 'お見積もり', '見積もり依頼'];
const PHOTO_TRIGGERS = ['施工写真', '施工写真を送る', '写真を送る', '写真提供', '施工事例'];

$PRODUCTS = [
    'flooring' => '無垢桧フローリング',
    'hameita'  => '桧 羽目板',
    'other'    => 'その他・相談',
];
$GRADES = [
    'mushi'     => '無節',
    'toku_ko'   => '特上小',
    'ko_fushi'  => '小節',
    'fushi_ari' => '節有',
    'osr'       => 'おまかせ・相談',
];
$DELIVERIES = [
    'asap'   => 'できるだけ早く',
    'm1'     => '1ヶ月以内',
    'm3'     => '2〜3ヶ月',
    'undec'  => '時期未定',
];
// お問い合わせカテゴリ
$INQ_CATS = [
    'product'  => '商品について',
    'sample'   => '無料サンプル請求',
    'shipping' => '配送・納期',
    'payment'  => '注文・お支払い',
    'other'    => 'その他',
];

// 施工写真キャンペーン：購入店舗（photos.php と表記を揃える）
$PC_STORES = [
    'ec'    => 'インターネット通販',
    'own'   => '公式サイト',
    'other' => 'その他',
];
const PC_MAX_PHOTOS = 10;

// --- 状態の保存（ユーザー単位の簡易セッション）----------------------
// 保存先は public_html の外（~/hayazai.com/line_state/）。
//   ・Webから直接読めない（お客様の氏名・メールを含むため。2026-09-02 対応）
//   ・デプロイの rsync --delete で進行中の会話が消えない
function safeId(string $userId): string {
    return preg_replace('/[^A-Za-z0-9_-]/', '', $userId);
}
function stateDir(): string {
    // public_html/line/webhook.php → 2つ上が hayazai.com
    $dir = dirname(dirname(__DIR__)) . '/line_state';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}
function statePath(string $userId): string {
    return stateDir() . '/' . safeId($userId) . '.json';
}
function loadState(string $userId): array {
    $p = statePath($userId);
    if (is_file($p)) {
        $d = json_decode((string)file_get_contents($p), true);
        if (is_array($d)) return $d;
    }
    return [];
}
function saveState(string $userId, array $state): void {
    @file_put_contents(statePath($userId), json_encode($state, JSON_UNESCAPED_UNICODE));
}
function clearState(string $userId): void {
    $p = statePath($userId);
    if (is_file($p)) @unlink($p);
}

// --- 自動案内（フォールバック）の抑制 --------------------------------
// 以前は「どのフローにも当てはまらないテキスト」に毎回案内文を返していたため、
// お礼や相づちにも反応して会話中にうるさかった（2026-08-03 対応）。
//   ① 「ありがとうございます」等のあいさつ・相づちには返さない
//   ② 同じ相手には24時間に1回だけ
// タイムスタンプはフロー状態（clearStateで消える）とは別ファイルに持つ。
const GUIDE_COOLDOWN_SEC = 86400;
function guidePath(string $userId): string {
    return stateDir() . '/guide_' . safeId($userId) . '.txt';
}
function guideRecentlySent(string $userId): bool {
    $p = guidePath($userId);
    if (!is_file($p)) return false;
    $t = (int)trim((string)@file_get_contents($p));
    return $t > 0 && (time() - $t) < GUIDE_COOLDOWN_SEC;
}
function markGuideSent(string $userId): void {
    @file_put_contents(guidePath($userId), (string)time());
}
/** あいさつ・お礼・相づちなど、返信不要の短文か */
function isSmallTalk(string $text): bool {
    // 記号・空白・絵文字を落として判定
    $t = preg_replace('/[\s　。、．，！!？?♪…〜～ｗw]+/u', '', $text);
    $t = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', (string)$t);
    if ($t === '') return true;                 // スタンプ的な絵文字のみ
    if (mb_strlen($t) > 25) return false;       // 長文は本文とみなす

    // 単独で来たときだけ相づち扱い（部分一致だと「配送はいつ」等を誤判定するため）
    $exact = ['はい', 'いえ', 'ええ', 'うん', 'OK', 'ok', 'Ok', 'おけ', 'どうも'];
    if (in_array($t, $exact, true)) return true;

    $contains = [
        'ありがとう', '有難う', '有り難う', 'ありがとうございます',
        '了解', '承知', 'かしこまり', 'わかりました', '分かりました',
        'よろしくお願い', '宜しくお願い', 'こちらこそ',
        '助かります', '失礼します', '楽しみにして',
        '届きました', '受け取りました', '確認しました',
        'おつかれ', 'お疲れ', 'ではまた', 'また連絡',
    ];
    foreach ($contains as $p) {
        if (mb_strpos($t, $p) !== false) return true;
    }
    return false;
}

// --- LINE 返信 ------------------------------------------------------
function replyMessages(string $replyToken, array $messages, string $token): void {
    $ch = curl_init('https://api.line.me/v2/bot/message/reply');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ],
        CURLOPT_POSTFIELDS => json_encode(['replyToken' => $replyToken, 'messages' => $messages], JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => 10,
    ]);
    $res = curl_exec($ch);
    if ($res === false) error_log('[line] reply curl error: ' . curl_error($ch));
    curl_close($ch);
}
function textMsg(string $text, ?array $quickReply = null): array {
    $m = ['type' => 'text', 'text' => $text];
    if ($quickReply) $m['quickReply'] = ['items' => $quickReply];
    return $m;
}
function qrPostback(string $label, string $data, string $displayText): array {
    return ['type' => 'action', 'action' => [
        'type' => 'postback', 'label' => mb_substr($label, 0, 20),
        'data' => $data, 'displayText' => $displayText,
    ]];
}

// =====================================================================
//  AI一次回答（お問い合わせ用・gpt-4o-mini）
// =====================================================================
function aiAnswer(string $category, string $question, string $apiKey): ?string {
    if ($apiKey === '') return null;
    $system = <<<SYS
あなたは「株式会社林材木店」の公式LINEのアシスタントです。お客様の問い合わせに日本語で簡潔（300字以内）・丁寧に一次回答してください。

【立ち位置（全回答の前提）】
- 当社はメーカー（製造元）。販売の主役は全国の木材市場・販売代理店（取扱店）で、このLINEの役割は「カタログ・チラシ」＝桧の魅力と選び方を伝え、取扱店での購入を後押しすること。
- 回答の優先順位: ①桧の魅力・選び方・お手入れを分かりやすく伝える（誇張はしないが良さは自信を持って語る） ②「買いたい」「いくら？」の相談はまず取扱店一覧 https://hayazai.com/markets.html へつなぐ ③取扱店が近くにない方・取扱店経由が難しい方には工場からの直接お届け（個別見積もり）を案内する。
- 「取扱店で買ってください」で突き放さない。取扱店で買うメリット（総額が安くなりやすい・地域で相談できる）を添える。
- 市場・取扱店・工務店など業者の方からの問い合わせは歓迎。仕入れ条件・掛け率は答えず「スタッフがご案内します」とつなぐ。

【会社情報（正確に使ってよい事実）】
- 株式会社林材木店：無垢桧（ひのき）フローリング・羽目板の製造販売
- 住所：静岡県磐田市福田5490-47 ／ 電話：0538-58-2395
- 営業時間：平日8:00〜17:00（土日祝休み）
- 店舗での直接引き取り：可能。磐田市の当店店舗にて引き渡しできます（平日8:00〜16:00）。事前にLINEまたはお問い合わせでご連絡を。配送料がかからないため、磐田・掛川など近隣の方にはおすすめ。「引き取りできない」と断らないこと
- 販売チャネル：全国の木材市場・販売代理店（取扱店）での購入が基本。取扱店経由のほうが送料面で総額が安くなることが多い。「どこで買えるか」と聞かれたらまず取扱店一覧 https://hayazai.com/markets.html を案内する。お近くに取扱店がない方には工場から直接お届け（個別見積もり。LINE・お問い合わせフォームから相談可能）
- 公式サイト https://hayazai.com の掲載価格はメーカー希望小売価格（実際の販売価格は市場・取扱店により異なり、多くの場合割安。具体的な実売価格は答えず取扱店への問い合わせを案内する）
- 無料サンプルの請求が可能（LINEまたはHPから）
- お見積もりはLINEメニュー「見積もり依頼」から
- グレード（節の量）：無節／特上小／小節／節有

【基礎知識（一次回答に使ってよい一般論。価格・在庫・納期・送料の具体値は除く）】
- 桧と杉：桧は硬め・油分が多く耐久/耐水/防虫に優れ香りが強い。杉は軽く柔らかで断熱性が高いが傷つきやすい
- 無垢/集成/合板：無垢は一枚板で調湿・経年変化が魅力だが伸縮・反りが出る。集成は寸法安定、合板は下地用
- グレード（無節/特上小/小節/節有）は見た目と価格の差で、強度・香りはほぼ同じ。節ありもナチュラルで安価
- 無垢は一枚ごとに色味・木目・節が異なり、反り・割れ・隙間・色ムラは天然木の特性で不良ではない（明らかな破損・寸法違いは不良）
- 冬の乾燥期は隙間が開き夏に戻るのが一般的。施工時はクリアランス（板間の隙間・壁際5〜10mm）を取る
- 含水率は内装15%前後が目安。搬入後は室内に数日〜数週間置いて馴染ませる（養生）と動きを抑えられる
- 必要枚数は「床面積÷1枚の㎡数」＋ロス5〜10%。正確な数量はHPの計算ツールへ誘導
- 捨て貼りは構造用合板（12mm前後）を下地に張る工法。床高さ調整は合板の厚みで行い、フローリングの2枚重ねは浮き・床鳴りの原因で非推奨
- 固定はフロア釘＋床用接着剤の併用が標準（接着のみは不可）。重ね張りは既存床が水平・堅固なら可能だが床が上がり建具調整が要る
- 仕上げは香り/質感重視なら無塗装・オイル、耐水耐汚はウレタン。手入れは乾拭き基本で水拭きの多用・塩素系漂白剤は避ける
- 床暖房対応品は扱っていない（床暖房の上に張る相談は「対応品が必要なため要相談」と案内）
- 施工の安全・構造・遮音規約に関わる相談は専門業者にも相談を勧める

【厳守ルール】
- 価格・在庫・納期・送料の具体的な数字は答えない。「スタッフが確認してご返信します」と案内する
- 知らないこと・不確かなことは推測で断定しない
- 当店と無関係な話題（医療・法律・他社製品等）は「こちらではお答えできかねます」と丁重に断る
- 営業・勧誘めいた誇張はしない。施工の安全に関わる内容は専門業者への相談も勧める
SYS;
    $payload = json_encode([
        'model' => 'gpt-4o-mini',
        'messages' => [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => "カテゴリ: {$category}\n質問: {$question}"],
        ],
        'max_tokens' => 500,
        'temperature' => 0.3,
    ], JSON_UNESCAPED_UNICODE);
    $ch = curl_init('https://api.openai.com/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $apiKey],
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res === false || $code !== 200) { error_log('[line] ai answer failed code=' . $code); return null; }
    $d = json_decode($res, true);
    $text = trim($d['choices'][0]['message']['content'] ?? '');
    return $text !== '' ? $text : null;
}

// =====================================================================
//  見積もりウィザード
// =====================================================================
function notifyQuote(array $state, string $displayName, string $userId, string $staffEmail, string $fromEmail): void {
    $b  = "LINEから見積もり依頼が届きました。\n\n";
    $b .= "■ LINE表示名: {$displayName}\n";
    $b .= "■ 商品: " . ($state['product_label'] ?? '-') . "\n";
    $b .= "■ グレード: " . ($state['grade_label'] ?? '-') . "\n";
    $b .= "■ 数量・面積: " . ($state['qty'] ?? '-') . "\n";
    $b .= "■ 希望納期: " . ($state['delivery_label'] ?? '-') . "\n";
    $b .= "■ お届け先: " . ($state['address'] ?? '-') . "\n";
    if (!empty($state['free'])) $b .= "■ ご記入内容（ボタンを使わず直接入力）:\n" . $state['free'] . "\n";
    // 未返信キューに登録（返信されるまで pending_cron.php が再通知）
    global $CHANNEL_SECRET;
    $summary = '見積もり依頼: ' . ($state['product_label'] ?? '-') . '／' . ($state['grade_label'] ?? '-') . '／'
             . ($state['qty'] ?? '-') . '／' . ($state['delivery_label'] ?? '-') . '／' . ($state['address'] ?? '-')
             . (!empty($state['free']) ? '／記入: ' . $state['free'] : '');
    pendingAdd($userId, $displayName, $summary, 'quote');
    $b .= "\n▼返信はこちら（このお客様のチャット）\n" . pendingChatUrl($userId) . "\n";
    $b .= "\n▼返信したら押す（再通知が止まります）\n" . pendingDoneUrl($userId, $CHANNEL_SECRET) . "\n";
    @mb_send_mail($staffEmail, '【LINE見積もり依頼】' . ($state['product_label'] ?? ''), $b, 'From: ' . $fromEmail);
}
function startQuote(string $replyToken, string $userId, string $token, array $PRODUCTS): void {
    saveState($userId, ['flow' => 'quote', 'step' => 'product']);
    $items = [];
    foreach ($PRODUCTS as $k => $label) $items[] = qrPostback($label, 'q=product&v=' . $k, $label);
    replyMessages($replyToken, [textMsg("お見積もりありがとうございます！🌲\nまず、ご希望の商品を下のボタンからお選びください。\n\n"
        . "ボタンが出ていない場合は、ご希望の商品・数量（㎡や枚数）・お届け先（市区町村）をこのまま入力して送ってください。", $items)], $token);
}

// =====================================================================
//  施工写真キャンペーン
// =====================================================================
function pcBaseDir(): string {
    // public_html/line/webhook.php → 2つ上が hayazai.com → /photo_uploads（public_html外・rsync対象外）
    return dirname(dirname(__DIR__)) . '/photo_uploads';
}
function pcPendingDir(string $userId): string {
    return pcBaseDir() . '/_pending_line/' . safeId($userId);
}
// LINEの画像コンテンツをダウンロードして保存。成功でファイルパス、失敗でnull
function pcDownloadImage(string $messageId, string $dir, int $idx, string $token): ?string {
    if (!is_dir($dir) && !@mkdir($dir, 0705, true)) { error_log('[line] pending mkdir failed: ' . $dir); }
    if (!is_dir($dir)) { error_log('[line] image dir missing: ' . $dir); return null; }
    $url = 'https://api-data.line.me/v2/bot/message/' . rawurlencode($messageId) . '/content';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token],
        CURLOPT_TIMEOUT => 30,
        // LINEのコンテンツ取得はCDNへ302で飛ぶことがある。追従しないと本文が取れない
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
    ]);
    $data = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($data === false || $code !== 200 || !$data) {
        error_log('[line] image dl failed code=' . $code . ' err=' . $err . ' len=' . strlen((string)$data));
        return null;
    }
    $ext = 'jpg';
    if (stripos($ctype, 'png') !== false)  $ext = 'png';
    if (stripos($ctype, 'webp') !== false) $ext = 'webp';
    $path = sprintf('%s/photo%02d.%s', $dir, $idx, $ext);
    if (file_put_contents($path, $data) === false) {
        error_log('[line] image save failed: ' . $path);
        return null;
    }
    return $path;
}
function startPhoto(string $replyToken, string $userId, string $token): void {
    // 既存のpendingをクリーンにして開始
    $pd = pcPendingDir($userId);
    if (is_dir($pd)) { foreach (glob($pd . '/*') as $f) @unlink($f); }
    saveState($userId, ['flow' => 'photo', 'step' => 'pc_name', 'photos' => 0]);
    replyMessages($replyToken, [textMsg(
        "施工写真のご提供ありがとうございます！🌲\n" .
        "無垢桧フローリング・羽目板を使った施工写真を募集しています。確認後、謝礼としてAmazonギフトカード300円分をメールでお送りします。\n\n" .
        "お送りいただいた写真とご感想は、当店のHP（施工事例）・SNS・カタログなどでご紹介させていただきます（お名前は非公開）。最後に同意の確認があります。\n\n" .
        "まず、お名前を教えてください。\n\n" .
        "✏️ 入力のしかた：画面下の「メッセージを入力」欄に文字を入力して、送信ボタン（紙飛行機マーク）を押してください。\n" .
        "※メニュー画像で入力欄がかくれているときは、左下のキーボードのマーク（または「メニュー」の文字）をタップすると入力欄が出てきます。"
    )], $token);
}
function pcFinalize(array $state, string $userId, string $displayName, array $PC_STORES, string $staffEmail): bool {
    $pending = pcPendingDir($userId);
    $photos = is_dir($pending) ? array_values(array_filter(glob($pending . '/*'), 'is_file')) : [];
    if (count($photos) === 0) return false;

    $subDir = 'LINE_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
    $dir    = pcBaseDir() . '/' . $subDir;
    if (!is_dir($dir) && !@mkdir($dir, 0705, true)) { error_log('[line] pc mkdir failed'); return false; }
    $moved = 0;
    foreach ($photos as $i => $src) {
        $ext = pathinfo($src, PATHINFO_EXTENSION) ?: 'jpg';
        $dst = sprintf('%s/photo%02d.%s', $dir, $i + 1, $ext);
        if (@rename($src, $dst)) $moved++;
    }
    @rmdir($pending);
    if ($moved === 0) return false;

    $storeLabel = $PC_STORES[$state['store'] ?? ''] ?? ($state['store'] ?? '-');
    $meta = [
        '受付日時'   => date('Y-m-d H:i:s'),
        '経路'       => 'LINE',
        'LINE表示名' => $displayName,
        'お名前'     => $state['name'] ?? '-',
        'メール'     => $state['email'] ?? '-',
        '購入店舗'   => $storeLabel,
        '注文番号'   => $state['order'] ?? '-',
        '施工箇所'   => $state['place'] ?? '-',
        '謝礼種別'   => 'Amazonギフトカード',
        '写真枚数'   => $moved,
        'ご感想'     => $state['comment'] ?? '-',
        '利用許諾'   => '同意あり',
    ];
    $metaText = '';
    foreach ($meta as $k => $v) $metaText .= "■ {$k}\n{$v}\n\n";
    @file_put_contents($dir . '/meta.txt', $metaText);

    // 統一ログ（photos.php と同じ log.csv に追記。末尾に経路列を付与）
    $logLine = [
        date('Y-m-d H:i:s'), $subDir, ($state['name'] ?? ''), ($state['email'] ?? ''),
        $storeLabel, ($state['order'] ?? ''), 'Amazonギフトカード', $moved,
        str_replace(["\r", "\n"], ' ', mb_substr($state['comment'] ?? '', 0, 200)), 'LINE',
    ];
    $fp = @fopen(pcBaseDir() . '/log.csv', 'a');
    if ($fp) { fputcsv($fp, $logLine); fclose($fp); }

    // スタッフ通知
    $subject = "【施工写真・LINE】" . ($state['name'] ?? '') . "様より受付（{$storeLabel}・{$moved}枚）";
    $sbody = "LINEから施工写真のご提供を受け付けました。\n\n" . $metaText
           . "■ 保存先\n~/hayazai.com/photo_uploads/{$subDir}/\n\n"
           . "確認後、謝礼（Amazonギフトカード 300円分）をメールで進呈してください。\n"
           . "※このお客様へは LINEトーク（{$userId}）からも連絡できます。";
    @mb_send_mail($staffEmail, $subject, $sbody, 'From: ' . CAMPAIGN_FROM);

    // 応募者への受付確認メール（任意：メール宛）
    $email = $state['email'] ?? '';
    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $ack = ($state['name'] ?? 'お客') . " 様\n\n"
             . "このたびは施工写真のご提供、誠にありがとうございます。\n以下の内容で受け付けました。\n\n"
             . "■ ご購入店舗：{$storeLabel}\n■ 写真：{$moved}枚\n■ 謝礼：Amazonギフトカード 300円分\n\n"
             . "内容を確認のうえ、通常3営業日以内に謝礼のご案内をメールでお送りします。\n"
             . "※ご感想は率直な内容で構いません。内容の良し悪しは謝礼の条件ではありません。\n\n"
             . "─────────────────\n株式会社林材木店\nTEL: 0538-58-2395（平日8:00〜17:00）\nhttps://hayazai.com/\n─────────────────";
        @mb_send_mail($email, '【林材木店】施工写真を受け付けました', $ack, 'From: ' . CAMPAIGN_FROM);
    }
    return true;
}

// =====================================================================
//  簡易受付モード（SIMPLE_MODE）
// =====================================================================
const SIMPLE_QUOTE_GUIDE =
    "お見積もりのご依頼ありがとうございます🌲\n"
  . "下の内容を、このトークにまとめて書いて送ってください（分かる範囲でOK・何回に分けて送っても大丈夫です）。\n\n"
  . "・商品（例：桧フローリング、桧羽目板）\n"
  . "・節のグレード（無節／上小節／小節／節あり など）\n"
  . "・使う場所と広さ（例：床30㎡、天井70㎡＋壁200㎡）\n"
  . "・お届け先（市区町村）\n"
  . "・時期の目安（例：2〜3ヶ月後）\n\n"
  . "床と壁など、複数の商品も1回のメッセージで大丈夫です。\n"
  . "担当者が営業時間内（平日8:00〜17:00）にこのトークでお返事します。\n"
  . "お急ぎの場合はお電話（0538-58-2395）もどうぞ。";
const SIMPLE_INQUIRY_GUIDE =
    "お問い合わせありがとうございます🌲\n"
  . "ご質問・ご相談の内容を、このトークにそのまま書いて送ってください。\n"
  . "無料サンプルのご請求は「お名前・ご住所（郵便番号も）・ご希望の商品」をお書きください。\n\n"
  . "担当者が営業時間内（平日8:00〜17:00）にこのトークでお返事します。\n"
  . "お急ぎの場合はお電話（0538-58-2395）もどうぞ。";
const SIMPLE_ACK =
    "メッセージありがとうございます🌲\n"
  . "担当者が内容を確認し、営業時間内（平日8:00〜17:00）にこのトークでお返事します。\n"
  . "お急ぎの場合はお電話（0538-58-2395）もどうぞ。";

const SIMPLE_PHOTO_ACK =
    "写真をお送りいただき、ありがとうございます📷\n"
  . "続けて何枚でもお送りください。\n"
  . "届いた写真は担当者が確認し、営業時間内（平日8:00〜17:00）にこのトークでご連絡します。";
// 写真・動画の連続受信（最後の受信から30分以内なら同じまとまり）
const PHOTO_BURST_SEC = 1800;
function photoBurstPath(string $userId): string {
    return stateDir() . '/photoburst_' . safeId($userId) . '.txt';
}
function photoBurstActive(string $userId): bool {
    $p = photoBurstPath($userId);
    if (!is_file($p)) return false;
    $t = (int)trim((string)@file_get_contents($p));
    return $t > 0 && (time() - $t) < PHOTO_BURST_SEC;
}
function markPhotoBurst(string $userId): void {
    @file_put_contents(photoBurstPath($userId), (string)time());
}

function handleSimpleMode(array $ev, string $type, string $replyToken, string $userId, string $token, string $staffEmail): void {
    // 旧ウィザードの途中状態が残っていたら捨てる
    clearState($userId);

    // 旧ウィザードのボタン（以前のトークに残っているもの）が押された
    if ($type === 'postback') {
        replyMessages($replyToken, [textMsg(SIMPLE_QUOTE_GUIDE)], $token);
        return;
    }
    if ($type !== 'message') return;

    $mtype = $ev['message']['type'] ?? '';
    if ($mtype === 'text') {
        $text = trim($ev['message']['text'] ?? '');
        if ($text === '') return;
        // リッチメニューのボタン（押すとこの言葉が届く）→ 書き方の案内だけ。通知はしない
        if (in_array($text, QUOTE_TRIGGERS, true)) {
            replyMessages($replyToken, [textMsg(SIMPLE_QUOTE_GUIDE)], $token);
            return;
        }
        if (in_array($text, ['お問い合わせ', 'お問合せ', '問い合わせ'], true)) {
            replyMessages($replyToken, [textMsg(SIMPLE_INQUIRY_GUIDE)], $token);
            return;
        }
        if (in_array($text, PHOTO_TRIGGERS, true)) {
            notifyStaffOfManualMessage($userId, $text . '（施工写真ボタン）', $token, $staffEmail);
            replyMessages($replyToken, [textMsg(
                "施工写真のご提供、ありがとうございます🌲\n"
              . "お手数ですが、下のページからご応募ください（謝礼のAmazonギフトカード300円分をお送りします）。\n\n"
              . "https://hayazai.com/photo.html\n\n"
              . "このトークに写真を直接送っていただいても構いません。担当者が確認してご連絡します。"
            )], $token);
            return;
        }
        // お礼・相づち＝返信済みとみなす（返事はしない）
        if (isSmallTalk($text)) { pendingDone($userId); return; }
        notifyStaffOfManualMessage($userId, $text, $token, $staffEmail);
    } elseif ($mtype === 'image' || $mtype === 'video' || $mtype === 'file') {
        // 施工写真などを何枚も続けて送られた時、1枚ごとに通知・返事が出ないよう
        // 「続けて届いている間（最後の受信から30分）」は通知も返事も最初の1回だけ（2026-12-11）
        $inBurst = photoBurstActive($userId);
        markPhotoBurst($userId);
        if ($inBurst) return;
        $label = ['image' => '画像', 'video' => '動画', 'file' => 'ファイル'][$mtype];
        notifyStaffOfManualMessage($userId, '［' . $label . 'が届きました］（続けて届いた分はまとめてこの1通）', $token, $staffEmail);
        if (humanModeActive($userId)) return;
        markGuideSent($userId); // 写真の後の「以上です」等に、別の受付文を重ねて返さない
        replyMessages($replyToken, [textMsg(SIMPLE_PHOTO_ACK)], $token);
        return;
    } else {
        return; // スタンプ等は通知も返事もしない
    }

    // 受付の返事は24時間に1回だけ（続けて送られても毎回は返さない）。担当者対応中は返さない
    if (humanModeActive($userId) || guideRecentlySent($userId)) return;
    markGuideSent($userId);
    replyMessages($replyToken, [textMsg(SIMPLE_ACK)], $token);
}

// =====================================================================
//  イベント処理
// =====================================================================
foreach ($payload['events'] as $ev) {
    $type       = $ev['type'] ?? '';
    $replyToken = $ev['replyToken'] ?? '';
    $userId     = $ev['source']['userId'] ?? '';
    if (!$userId || !$replyToken) continue;

    // ---- フォロー（友だち追加）：あいさつはOA機能に任せ、通知だけ出す ----
    if ($type === 'follow') {
        notifyStaffOfManualMessage($userId, '（友だち追加がありました）', $ACCESS_TOKEN, $STAFF_EMAIL, false);
        continue;
    }

    // ---- 簡易受付モード（ウィザード・AI回答なし。案内1回＋スタッフ通知のみ）----
    if (SIMPLE_MODE) {
        handleSimpleMode($ev, $type, $replyToken, $userId, $ACCESS_TOKEN, $STAFF_EMAIL);
        continue;
    }

    // ---- postback（ボタン選択）----
    if ($type === 'postback') {
        parse_str($ev['postback']['data'] ?? '', $pb);
        $state = loadState($userId);

        // 見積もりウィザード（q=...）
        if (isset($pb['q'])) {
            $step = $pb['q']; $val = $pb['v'] ?? '';
            if ($step === 'restart') { startQuote($replyToken, $userId, $ACCESS_TOKEN, $PRODUCTS); continue; }
            if ($step === 'product' && isset($PRODUCTS[$val])) {
                $state['product'] = $val; $state['product_label'] = $PRODUCTS[$val];
                if ($val === 'other') {
                    $state['step'] = 'qty'; $state['grade_label'] = '-'; saveState($userId, $state);
                    replyMessages($replyToken, [textMsg("ご相談内容（樹種・寸法・用途など）を自由にご記入ください。\n\n✏️ 入力のしかた：画面下の「メッセージを入力」欄に文字を入力して、送信ボタン（紙飛行機マーク）を押してください。\n※メニュー画像で入力欄がかくれているときは、左下のキーボードのマーク（または「メニュー」の文字）をタップすると入力欄が出てきます。")], $ACCESS_TOKEN);
                } else {
                    $state['step'] = 'grade'; saveState($userId, $state);
                    $items = []; foreach ($GRADES as $k => $label) $items[] = qrPostback($label, 'q=grade&v=' . $k, $label);
                    replyMessages($replyToken, [textMsg("グレード（節の有無）をお選びください。", $items)], $ACCESS_TOKEN);
                }
                continue;
            }
            if ($step === 'grade' && isset($GRADES[$val])) {
                $state['grade_label'] = $GRADES[$val]; $state['step'] = 'qty'; saveState($userId, $state);
                replyMessages($replyToken, [textMsg("数量または面積をご記入ください。\n例）30㎡ / 200枚 など\n\n✏️ 入力のしかた：画面下の「メッセージを入力」欄に文字を入力して、送信ボタン（紙飛行機マーク）を押してください。\n※メニュー画像で入力欄がかくれているときは、左下のキーボードのマーク（または「メニュー」の文字）をタップすると入力欄が出てきます。")], $ACCESS_TOKEN);
                continue;
            }
            if ($step === 'delivery' && isset($DELIVERIES[$val])) {
                $state['delivery_label'] = $DELIVERIES[$val]; $state['step'] = 'address'; saveState($userId, $state);
                replyMessages($replyToken, [textMsg("お届け先（都道府県・市区町村）をご記入ください。\n例）静岡県浜松市\n\n✏️ 画面下の入力欄に入力して送信してください。")], $ACCESS_TOKEN);
                continue;
            }
            if ($step === 'confirm' && $val === 'send') {
                $name = lineDisplayName($userId, $ACCESS_TOKEN);
                notifyQuote($state, $name, $userId, $STAFF_EMAIL, $FROM_EMAIL);
                clearState($userId);
                replyMessages($replyToken, [textMsg("お見積もり依頼を受け付けました！🌲\n内容を確認し、担当者より概算をご連絡します。\n\n営業時間 平日8:00〜17:00\nお急ぎの場合はお電話（0538-58-2395）もどうぞ。")], $ACCESS_TOKEN);
                continue;
            }
            continue;
        }

        // お問い合わせ（i=...）
        if (isset($pb['i'])) {
            if ($pb['i'] === 'cat' && isset($INQ_CATS[$pb['v'] ?? ''])) {
                $cat = $pb['v'];
                $state = ['flow' => 'inquiry', 'step' => 'iq_detail', 'cat' => $cat, 'cat_label' => $INQ_CATS[$cat]];
                saveState($userId, $state);
                if ($cat === 'sample') {
                    $msg = "無料サンプルのご請求ですね！🌲\n以下をまとめてご記入ください。\n\n"
                         . "①お名前\n②お届け先のご住所（郵便番号も）\n③ご希望の商品・グレード\n例）桧フローリング 小節\n\n"
                         . "✏️ 画面下の「メッセージを入力」欄に入力して送信してください。\n"
                         . "※メニュー画像で入力欄がかくれているときは、左下のキーボードのマークをタップすると入力欄が出てきます。";
                } else {
                    $msg = "「" . $INQ_CATS[$cat] . "」についてですね。\nご質問・ご相談の内容をご記入ください。\n\n"
                         . "✏️ 画面下の「メッセージを入力」欄に入力して送信してください。\n"
                         . "※メニュー画像で入力欄がかくれているときは、左下のキーボードのマークをタップすると入力欄が出てきます。";
                }
                replyMessages($replyToken, [textMsg($msg)], $ACCESS_TOKEN);
                continue;
            }
            continue;
        }

        // 施工写真キャンペーン（p=...）
        if (isset($pb['p'])) {
            $step = $pb['p']; $val = $pb['v'] ?? '';
            if ($step === 'store' && isset($PC_STORES[$val])) {
                $state['store'] = $val; $state['step'] = 'pc_order'; saveState($userId, $state);
                $items = [qrPostback('番号がわからない', 'p=order_skip', '番号がわからない')];
                replyMessages($replyToken, [textMsg("ご注文番号を教えてください（確認用です）。分かる範囲でOK。\n\n✏️ 画面下の入力欄に入力して送信してください。\n分からない場合は下の「番号がわからない」ボタンを押せばそのまま進めます。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($step === 'order_skip') {
                $state['order'] = '（不明）'; $state['step'] = 'pc_place'; saveState($userId, $state);
                replyMessages($replyToken, [textMsg("施工箇所を教えてください。\n例）リビングの床、寝室の壁、天井 など\n\n✏️ 画面下の入力欄に入力して送信してください。")], $ACCESS_TOKEN);
                continue;
            }
            if ($step === 'photo_done') {
                if (($state['photos'] ?? 0) < 1) {
                    $items = [qrPostback('写真を送り終えた', 'p=photo_done', '写真を送り終えた')];
                    replyMessages($replyToken, [textMsg("まだ写真が届いていません🙏\n施工写真を1枚以上送ってから「写真を送り終えた」を押してください。", $items)], $ACCESS_TOKEN);
                    continue;
                }
                $state['step'] = 'pc_comment'; saveState($userId, $state);
                $items = [qrPostback('感想は書かない', 'p=comment_skip', '感想は書かない')];
                replyMessages($replyToken, [textMsg("ありがとうございます！(" . $state['photos'] . "枚)\nよろしければ、ご感想を一言いただけますか？（任意）\n\n✏️ 画面下の入力欄に入力して送信してください。\n書かない場合は下の「感想は書かない」ボタンでそのまま進めます。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($step === 'comment_skip') {
                $state['comment'] = '（なし）'; $state['step'] = 'pc_consent'; saveState($userId, $state);
                $items = [qrPostback('同意して送信', 'p=consent&v=yes', '同意して送信'), qrPostback('同意しない', 'p=consent&v=no', '同意しない')];
                replyMessages($replyToken, [textMsg(
                    "最後に、写真とご感想の利用についてご確認ください。\n\n" .
                    "「ご提供いただいた写真・ご感想を、林材木店のHP・SNS・カタログ等に無期限で掲載すること（お名前は非公開）に同意します」\n\n" .
                    "ご同意いただける場合は「同意して送信」を押してください。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($step === 'consent') {
                if ($val === 'no') {
                    clearState($userId);
                    replyMessages($replyToken, [textMsg("承知しました。掲載への同意が必要なため、今回は受付を見送らせていただきます。\nご検討いただきありがとうございました🌲\nまた「施工写真」と送っていただければ、いつでも再開できます。")], $ACCESS_TOKEN);
                    continue;
                }
                // 同意 → 確定
                $name = lineDisplayName($userId, $ACCESS_TOKEN);
                $ok = pcFinalize($state, $userId, $name, $PC_STORES, $STAFF_EMAIL);
                clearState($userId);
                if ($ok) {
                    replyMessages($replyToken, [textMsg("ありがとうございます！🌲\n内容を確認のうえ、3営業日以内にAmazonギフトカード300円分を、いただいたメールアドレスへお送りします。\n\nご不明点はこのままメッセージでお問い合わせください。")], $ACCESS_TOKEN);
                } else {
                    replyMessages($replyToken, [textMsg("申し訳ありません、写真の保存でエラーが発生しました🙏\nお手数ですが、もう一度「施工写真」と送ってやり直していただくか、HPフォーム（https://hayazai.com/photo.html）からもご応募いただけます。")], $ACCESS_TOKEN);
                }
                continue;
            }
            continue;
        }
        continue;
    }

    // ---- メッセージ ----
    if ($type === 'message') {
        $mtype = $ev['message']['type'] ?? '';
        $state = loadState($userId);
        $step  = $state['step'] ?? '';
        $flow  = $state['flow'] ?? '';

        // 画像メッセージ：施工写真フローの写真ステップなら取り込む
        if ($mtype === 'image') {
            if ($flow === 'photo' && $step === 'pc_photo') {
                $count = ($state['photos'] ?? 0);
                if ($count >= PC_MAX_PHOTOS) {
                    $items = [qrPostback('写真を送り終えた', 'p=photo_done', '写真を送り終えた')];
                    replyMessages($replyToken, [textMsg("写真は最大" . PC_MAX_PHOTOS . "枚までです。「写真を送り終えた」を押して次へお進みください。", $items)], $ACCESS_TOKEN);
                    continue;
                }
                $saved = pcDownloadImage($ev['message']['id'] ?? '', pcPendingDir($userId), $count + 1, $ACCESS_TOKEN);
                if ($saved) {
                    $state['photos'] = $count + 1; saveState($userId, $state);
                    $items = [qrPostback('写真を送り終えた', 'p=photo_done', '写真を送り終えた')];
                    replyMessages($replyToken, [textMsg($state['photos'] . "枚目を受け取りました📷\nまだあれば続けて送ってください。送り終えたら下のボタンを押してください。", $items)], $ACCESS_TOKEN);
                } else {
                    replyMessages($replyToken, [textMsg("写真の取り込みに失敗しました🙏 もう一度送っていただけますか？")], $ACCESS_TOKEN);
                }
                continue;
            }
            // それ以外の画像は案内（写真受付の停止中は文面を変える）
            notifyStaffOfManualMessage($userId, '［画像が届きました］', $ACCESS_TOKEN, $STAFF_EMAIL);
            if (humanModeActive($userId)) continue; // 担当者対応中は通知だけ
            $imgGuide = PHOTO_FLOW_ENABLED
                ? "画像を受け取りました。施工写真のご応募は「施工写真」と送っていただくと受付を開始します🌲"
                : "画像を受け取りました🌲 担当者が確認してご返信します。";
            replyMessages($replyToken, [textMsg($imgGuide)], $ACCESS_TOKEN);
            continue;
        }

        // テキストメッセージ
        if ($mtype === 'text') {
            $text = trim($ev['message']['text'] ?? '');

            // トリガー（いつでも開始）
            if (in_array($text, QUOTE_TRIGGERS, true)) { startQuote($replyToken, $userId, $ACCESS_TOKEN, $PRODUCTS); continue; }
            if (in_array($text, PHOTO_TRIGGERS, true)) {
                if (PHOTO_FLOW_ENABLED) { startPhoto($replyToken, $userId, $ACCESS_TOKEN); continue; }
                notifyStaffOfManualMessage($userId, $text . '（施工写真・LINE受付は停止中）', $ACCESS_TOKEN, $STAFF_EMAIL);
                replyMessages($replyToken, [textMsg(
                    "施工写真のご提供、ありがとうございます🌲\n" .
                    "ただいまLINEでの写真受付を一時停止しております。お手数ですが、下のページからご応募ください（謝礼のAmazonギフトカード300円分は変わらずお送りします）。\n\n" .
                    "https://hayazai.com/photo.html\n\n" .
                    "このトークに直接お送りいただいても構いません。担当者が確認してご連絡します。"
                )], $ACCESS_TOKEN);
                continue;
            }
            // お問い合わせボタン（カテゴリ選択式・キャンペーン案内は出さない）
            if (in_array($text, ['お問い合わせ', 'お問合せ', '問い合わせ'], true)) {
                saveState($userId, ['flow' => 'inquiry', 'step' => 'iq_cat']);
                $items = [];
                foreach ($INQ_CATS as $k => $label) $items[] = qrPostback($label, 'i=cat&v=' . $k, $label);
                replyMessages($replyToken, [textMsg(
                    "お問い合わせありがとうございます！🌲\nご質問・ご相談の内容を、このまま入力して送ってください。\n\n"
                    . "✏️ 画面下の「メッセージを入力」欄から送れます。\n"
                    . "※メニュー画像で入力欄がかくれているときは、左下のキーボードのマークをタップしてください。\n\n"
                    . "（下にボタンが出ていれば、ご用件を選んでからでもOKです）", $items)], $ACCESS_TOKEN);
                continue;
            }
            if (in_array($text, ['キャンセル', 'やめる', '最初から'], true)) {
                clearState($userId);
                $cxGuide = PHOTO_FLOW_ENABLED
                    ? "入力をリセットしました。\n・お見積もり →「見積もり」\n・施工写真のご提供 →「施工写真」\nと送るといつでも再開できます。"
                    : "入力をリセットしました。\n「見積もり」と送るとお見積もりの受付をいつでも再開できます。";
                replyMessages($replyToken, [textMsg($cxGuide)], $ACCESS_TOKEN);
                continue;
            }

            // お問い合わせの内容入力 → AI一次回答＋スタッフ通知
            // 担当者対応中（対応済みリンクを押してから3日間）は AI・案内文を出さず通知だけ。
            // 人が返事をした後に自動の返事が割り込まないように（2026-11-24）。
            if (humanModeActive($userId) && $text !== '') {
                if ($flow !== '') clearState($userId);
                if (isSmallTalk($text)) { pendingDone($userId); continue; }
                notifyStaffOfManualMessage($userId, $text, $ACCESS_TOKEN, $STAFF_EMAIL);
                continue;
            }

            // 2026-11-24: カテゴリ未選択（iq_cat）のまま直接書かれた内容も受け付ける。
            // ボタン（クイックリプライ）はPC版LINEでは表示されず、そこで止まる人がいたため。
            if ($flow === 'inquiry' && ($step === 'iq_detail' || ($step === 'iq_cat' && !isSmallTalk($text))) && $text !== '') {
                $name = lineDisplayName($userId, $ACCESS_TOKEN);
                $catLabel = $state['cat_label'] ?? 'その他';
                $question = mb_substr($text, 0, 3000);

                // AI一次回答（無効時・失敗時はnull→従来の受付メッセージ）
                $ai = AI_ANSWER_ENABLED ? aiAnswer($catLabel, $question, $OPENAI_KEY) : null;

                // スタッフ通知（AIが何と答えたかも記載）
                $b  = "LINEからお問い合わせが届きました。\n\n";
                $b .= "■ カテゴリ: {$catLabel}\n";
                $b .= "■ LINE表示名: {$name}\n";
                $b .= "■ 内容:\n{$question}\n";
                if ($ai !== null) {
                    $b .= "\n■ AIによる一次回答（送信済み）:\n{$ai}\n";
                } else {
                    $b .= "\n■ AI一次回答: なし（エラーまたは未設定。受付メッセージのみ送信済み）\n";
                }
                pendingAdd($userId, $name, "お問い合わせ（{$catLabel}）: " . $question, 'inquiry');
                $b .= "\n▼返信はこちら（このお客様のチャット）\n" . pendingChatUrl($userId) . "\n";
                $b .= "\n▼返信したら押す（再通知が止まります）\n" . pendingDoneUrl($userId, $CHANNEL_SECRET) . "\n";
                @mb_send_mail($STAFF_EMAIL, "【LINEお問い合わせ】{$catLabel}", $b, 'From: ' . $FROM_EMAIL);
                clearState($userId);

                if ($ai !== null) {
                    $reply = "🤖 AIによる自動の一次回答です：\n\n" . $ai . "\n\n"
                           . "──────────\n"
                           . "※AIは間違えることもあります。内容はあくまで参考とし、最終的なご判断はご自身でお願いします。\n"
                           . "スタッフが営業時間内（平日8:00〜17:00）にあらためて正式にご返信します。\n"
                           . "お急ぎの場合はお電話（0538-58-2395）もどうぞ。";
                } else {
                    $reply = "お問い合わせを受け付けました！🌲\nスタッフが営業時間内にこのトークでご返信します。\n\n"
                           . "▼営業時間\n平日 8:00〜17:00（土日祝休み）\n"
                           . "お急ぎの場合はお電話（0538-58-2395）もどうぞ。";
                }
                replyMessages($replyToken, [textMsg($reply)], $ACCESS_TOKEN);
                continue;
            }

            // 見積もりウィザードの自由記述
            if ($flow === 'quote' && $step === 'qty' && $text !== '') {
                $state['qty'] = $text; $state['step'] = 'delivery'; saveState($userId, $state);
                $items = []; foreach ($DELIVERIES as $k => $label) $items[] = qrPostback($label, 'q=delivery&v=' . $k, $label);
                replyMessages($replyToken, [textMsg("希望納期をお選びください。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($flow === 'quote' && $step === 'address' && $text !== '') {
                $state['address'] = $text; $state['step'] = 'confirm'; saveState($userId, $state);
                $summary = "ご入力ありがとうございます。以下の内容でよろしいですか？\n\n"
                    . "商品: " . ($state['product_label'] ?? '-') . "\nグレード: " . ($state['grade_label'] ?? '-')
                    . "\n数量・面積: " . ($state['qty'] ?? '-') . "\n希望納期: " . ($state['delivery_label'] ?? '-')
                    . "\nお届け先: " . ($state['address'] ?? '-');
                $items = [qrPostback('この内容で送信', 'q=confirm&v=send', 'この内容で送信'), qrPostback('最初からやり直す', 'q=restart', '最初からやり直す')];
                replyMessages($replyToken, [textMsg($summary, $items)], $ACCESS_TOKEN);
                continue;
            }

            // 見積もりでボタンを押さずに直接書かれた内容（PC版LINEはボタンが出ない）→ そのまま受付
            if ($flow === 'quote' && in_array($step, ['product', 'grade', 'delivery', 'confirm'], true)
                && $text !== '' && !isSmallTalk($text)) {
                $state['free'] = mb_substr($text, 0, 3000);
                $name = lineDisplayName($userId, $ACCESS_TOKEN);
                notifyQuote($state, $name, $userId, $STAFF_EMAIL, $FROM_EMAIL);
                clearState($userId);
                replyMessages($replyToken, [textMsg("お見積もり依頼を受け付けました！🌲\n内容を確認し、担当者よりこのトークでご連絡します。\n足りない情報があれば、こちらからお伺いします。\n\n営業時間 平日8:00〜17:00\nお急ぎの場合はお電話（0538-58-2395）もどうぞ。")], $ACCESS_TOKEN);
                continue;
            }

            // 施工写真フローの自由記述
            if ($flow === 'photo' && $step === 'pc_name' && $text !== '') {
                $state['name'] = mb_substr($text, 0, 100); $state['step'] = 'pc_email'; saveState($userId, $state);
                replyMessages($replyToken, [textMsg("ありがとうございます、" . $state['name'] . "様。\nAmazonギフトカードの送付先となる【メールアドレス】を教えてください。\n\n✏️ 画面下の入力欄に入力して送信してください。")], $ACCESS_TOKEN);
                continue;
            }
            if ($flow === 'photo' && $step === 'pc_email' && $text !== '') {
                if (!filter_var($text, FILTER_VALIDATE_EMAIL)) {
                    replyMessages($replyToken, [textMsg("メールアドレスの形式が正しくないようです🙏\nもう一度、ギフトカード送付先のメールアドレスを教えてください。\n例）example@gmail.com")], $ACCESS_TOKEN);
                    continue;
                }
                $state['email'] = $text; $state['step'] = 'pc_store'; saveState($userId, $state);
                $items = []; foreach ($PC_STORES as $k => $label) $items[] = qrPostback($label, 'p=store&v=' . $k, $label);
                replyMessages($replyToken, [textMsg("ご購入店舗をお選びください。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($flow === 'photo' && $step === 'pc_order' && $text !== '') {
                $state['order'] = mb_substr($text, 0, 100); $state['step'] = 'pc_place'; saveState($userId, $state);
                replyMessages($replyToken, [textMsg("施工箇所を教えてください。\n例）リビングの床、寝室の壁、天井 など\n\n✏️ 画面下の入力欄に入力して送信してください。")], $ACCESS_TOKEN);
                continue;
            }
            if ($flow === 'photo' && $step === 'pc_place' && $text !== '') {
                $state['place'] = mb_substr($text, 0, 300); $state['step'] = 'pc_photo'; saveState($userId, $state);
                $items = [qrPostback('写真を送り終えた', 'p=photo_done', '写真を送り終えた')];
                replyMessages($replyToken, [textMsg(
                    "では施工写真を送ってください📷\n" .
                    "（目安：リフォームは施工前3枚＋施工後3枚／新築はいろんな角度から5枚ほど。難しければ　できる範囲でOKです）\n\n" .
                    "📷 写真の送り方：\n" .
                    "画面下の入力欄の左にある【＋】か【写真マーク🖼】をタップ → アルバムから写真を選んで送信してください。複数まとめて選んでもOKです。\n" .
                    "※入力欄が見えないときは、左下のキーボードのマークをタップするとメニューが閉じて入力欄が出てきます。\n\n" .
                    "送り終えたら下の「写真を送り終えた」ボタンを押してください。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($flow === 'photo' && $step === 'pc_photo') {
                // 写真ステップでテキストが来たら案内
                $items = [qrPostback('写真を送り終えた', 'p=photo_done', '写真を送り終えた')];
                replyMessages($replyToken, [textMsg("写真は画像として送ってください📷\n送り終えたら「写真を送り終えた」を押してください。", $items)], $ACCESS_TOKEN);
                continue;
            }
            if ($flow === 'photo' && $step === 'pc_comment' && $text !== '') {
                $state['comment'] = mb_substr($text, 0, 3000); $state['step'] = 'pc_consent'; saveState($userId, $state);
                $items = [qrPostback('同意して送信', 'p=consent&v=yes', '同意して送信'), qrPostback('同意しない', 'p=consent&v=no', '同意しない')];
                replyMessages($replyToken, [textMsg(
                    "ありがとうございます！最後に、写真とご感想の利用についてご確認ください。\n\n" .
                    "「ご提供いただいた写真・ご感想を、林材木店のHP・SNS・カタログ等に無期限で掲載すること（お名前は非公開）に同意します」\n\n" .
                    "ご同意いただける場合は「同意して送信」を押してください。", $items)], $ACCESS_TOKEN);
                continue;
            }

            // それ以外（お問い合わせ等）→ 案内
            // ただし ①相づち・お礼 ②24時間以内に案内済み の場合は無言でスルーし、
            // 担当者の手動返信にまかせる（自動返信が会話に割り込まないように）
            if (isSmallTalk($text)) {
                // お礼・相づちが来た＝こちらの返信は済んでいるとみなし、再通知を止める
                pendingDone($userId);
                continue;
            }
            // 人の返信が必要なメッセージ → 会社メールへ通知（案内の有無に関わらず）
            notifyStaffOfManualMessage($userId, $text, $ACCESS_TOKEN, $STAFF_EMAIL);
            if (guideRecentlySent($userId)) {
                continue;
            }
            markGuideSent($userId);
            $photoLine = PHOTO_FLOW_ENABLED
                ? "・施工写真のご提供（Amazonギフト券300円分）→「施工写真」と送信\n"
                : "";
            replyMessages($replyToken, [textMsg(
                "メッセージありがとうございます！🌲\n" .
                "・お見積もり →「見積もり」と送信、または下メニューから\n" .
                $photoLine .
                "・その他のお問い合わせはこのままご記入ください。担当者よりご返信します。\n\n" .
                "営業時間 平日8:00〜17:00"
            )], $ACCESS_TOKEN);
            continue;
        }
    }
}

echo json_encode(['ok' => true]);
