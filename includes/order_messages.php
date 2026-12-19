<?php
// The "Contact customer" section of admin/order.php: write to the customer
// from a template, preview the exact email, send it through Postmark and keep
// every attempt in order_messages (schema_v14). Loaded only by admin pages.

declare(strict_types=1);

function order_messages_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            db()->query('SELECT id, order_id, subject, body, sent_ok, error, created_at FROM order_messages WHERE 1 = 0');
            $ready = true;
        } catch (Throwable $ex) {
            $ready = false;
        }
    }
    return $ready;
}

// Saves one sent or failed email. Never throws.
function order_message_log(int $orderId, string $subject, string $body, bool $ok, ?string $error): void
{
    if (!order_messages_ready()) {
        return;
    }
    try {
        db()->prepare('INSERT INTO order_messages (order_id, subject, body, sent_ok, error, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$orderId, mb_substr($subject, 0, 200), $body, $ok ? 1 : 0, $error !== null ? mb_substr($error, 0, 255) : null, date('Y-m-d H:i:s')]);
    } catch (Throwable $ex) {
        error_log('order_messages insert failed: ' . $ex->getMessage());
    }
}

function order_messages_for(int $orderId): array
{
    if (!order_messages_ready()) {
        return [];
    }
    $st = db()->prepare('SELECT * FROM order_messages WHERE order_id = ? ORDER BY id DESC');
    $st->execute([$orderId]);
    return $st->fetchAll();
}

function order_first_name(array $order): string
{
    $first = trim(explode(' ', trim((string)$order['name']))[0] ?? '');
    return $first !== '' ? $first : 'there';
}

// Plain-text paragraphs (split on blank lines) as escaped HTML paragraphs.
function order_message_paragraphs(string $body): string
{
    $html = '';
    foreach (preg_split('/\R\s*\R/u', trim($body)) as $para) {
        if (trim($para) !== '') {
            $html .= '<p style="margin:0 0 14px;line-height:1.55">' . nl2br(e(trim($para)), false) . '</p>';
        }
    }
    return $html;
}

// The exact HTML and text a contact message is sent as.
function order_message_render(array $order, string $body): array
{
    $ref = strtoupper((string)$order['public_id']);
    $html = email_wrap('About your order #' . $ref, order_message_paragraphs($body), 'personal');
    $text = trim($body) . email_signature_text('personal');
    return [$html, $text];
}

// Sends one email to the order's customer and logs it. Returns [ok, error].
function order_email_customer(array $order, string $subject, string $html, string $text, string $logBody, string $tag): array
{
    $to = trim((string)$order['email']);
    if ($to === '') {
        return [false, 'This order has no email address.'];
    }
    $ok = postmark_send($to, $subject, $html, $text, $tag, (string)config('support_email') ?: null);
    $error = $ok ? null : (postmark_last_error() ?: 'Postmark did not accept the message.');
    order_message_log((int)$order['id'], $subject, $logBody, $ok, $error);
    return [$ok, $error];
}

function order_contact_subject(array $order): string
{
    return 'About your ' . config('store_name') . ' order #' . strtoupper((string)$order['public_id']);
}

// The starting texts. [item name] and the like are for the owner to replace.
function order_contact_templates(array $order): array
{
    $hi = 'Hi ' . order_first_name($order) . ',';
    $ref = '#' . strtoupper((string)$order['public_id']);
    return [
        'stock' => ['An item is out of stock', "$hi\n\nThank you for your order $ref. I'm sorry, but we've run out of [item name], so we can't send it.\n\n"
            . "We'll refund that item to your card and ship the rest of your order right away. If you'd rather we hold the whole order instead, just reply to this email and let us know."],
        'delay' => ['Shipping delay', "$hi\n\nThank you for your order $ref. It's taking us a little longer than usual to get it packed and out the door, and I'm sorry for the wait.\n\n"
            . "We expect it to ship by [date]. We'll email you the tracking number as soon as it's on its way."],
        'question' => ['Question about your order', "$hi\n\nThank you for your order $ref. We have a quick question before we ship it:\n\n[your question]\n\nJust reply to this email and we'll take care of the rest."],
        'blank' => ['Blank', "$hi\n\n"],
    ];
}

// Placeholders still in the text, such as [item name].
function order_message_placeholders(string $body): array
{
    preg_match_all('/\[(item name|date|your question)\]/i', $body, $m);
    return array_values(array_unique($m[0]));
}

function contact_error(?string $message = null): ?string
{
    if ($message !== null) {
        $_SESSION['contact_error'] = $message;
        return null;
    }
    $m = $_SESSION['contact_error'] ?? null;
    unset($_SESSION['contact_error']);
    return $m;
}

// Handles the contact forms. The caller has run csrf_check(). Never throws.
function contact_admin_post(array $order, string $action): void
{
    $id = (int)$order['id'];
    if (!order_messages_ready()) {
        contact_error('Run schema_v14_order_admin.sql in phpMyAdmin first.');
        return;
    }
    if (trim((string)$order['email']) === '') {
        contact_error('This order has no email address.');
        return;
    }
    $templates = order_contact_templates($order);
    switch ($action) {
        case 'preview':
            $subject = trim(preg_replace('/\s+/u', ' ', (string)($_POST['subject'] ?? '')));
            $body = str_replace("\r\n", "\n", (string)($_POST['body'] ?? ''));
            $template = (string)($_POST['template'] ?? '');
            $draft = ['subject' => mb_substr($subject, 0, 200), 'body' => mb_substr($body, 0, 10000), 'template' => isset($templates[$template]) ? $template : 'blank', 'token' => null];
            $errors = [];
            if ($subject === '' || mb_strlen($subject) > 200) {
                $errors[] = 'Enter a subject (up to 200 characters).';
            }
            if (trim($body) === '' || mb_strlen($body) > 10000) {
                $errors[] = 'Write a message (up to 10,000 characters).';
            }
            if (!$errors) {
                // One send per preview: the send form must bring this token back.
                $draft['token'] = bin2hex(random_bytes(16));
            }
            $_SESSION['contact_draft'][$id] = $draft;
            if ($errors) {
                contact_error(implode(' ', $errors));
            }
            return;
        case 'edit':
            if (isset($_SESSION['contact_draft'][$id])) {
                $_SESSION['contact_draft'][$id]['token'] = null;
            }
            return;
        case 'discard':
            unset($_SESSION['contact_draft'][$id]);
            return;
        case 'send':
            $draft = $_SESSION['contact_draft'][$id] ?? null;
            $token = (string)($_POST['send_token'] ?? '');
            if (!$draft || empty($draft['token']) || $token === '' || !hash_equals((string)$draft['token'], $token)) {
                contact_error('That message was already sent or is out of date. Nothing was sent again. Check the history below.');
                return;
            }
            // Used up before sending, so a double click or a replay sends nothing.
            unset($_SESSION['contact_draft'][$id]);
            session_write_close();
            session_start();
            [$html, $text] = order_message_render($order, $draft['body']);
            [$ok, $error] = order_email_customer($order, $draft['subject'], $html, $text, $draft['body'], 'order-message');
            if ($ok) {
                flash('Email sent to ' . $order['email'] . '.');
            } else {
                // Keep the text so the owner can try again.
                $draft['token'] = null;
                $_SESSION['contact_draft'][$id] = $draft;
                contact_error('The email did not send: ' . $error);
            }
            return;
    }
}

function contact_admin_section(array $order): void
{
    if (trim((string)$order['email']) === '') {
        return;
    }
    $id = (int)$order['id'];
    echo '<section class="label-box contact-box" id="contact"><h2>Contact customer</h2>';
    if (!order_messages_ready()) {
        echo '<p class="notice">Run <code>schema_v14_order_admin.sql</code> in phpMyAdmin to email customers from here.</p></section>';
        return;
    }
    $error = contact_error();
    if ($error !== null) {
        echo '<p class="error" role="alert">' . e($error) . '</p>';
    }
    $templates = order_contact_templates($order);
    $draft = $_SESSION['contact_draft'][$id] ?? null;
    $action = '/admin/order.php?id=' . $id . '#contact';

    if ($draft && !empty($draft['token'])) {
        [$html, $text] = order_message_render($order, $draft['body']);
        echo '<div class="msg-preview" id="contact-preview"><p class="msg-preview-head">This is the exact email ' . e($order['email']) . ' will get:</p>';
        $left = order_message_placeholders($draft['body']);
        if ($left) {
            echo '<p class="error">The message still has ' . e(implode(', ', $left)) . '. Edit it before sending.</p>';
        }
        echo '<dl class="label-facts"><dt>To</dt><dd>' . e($order['email']) . '</dd><dt>Reply to</dt><dd>' . e((string)config('support_email')) . '</dd>'
            . '<dt>Subject</dt><dd>' . e($draft['subject']) . '</dd></dl>';
        echo '<iframe class="msg-frame" title="Email preview" sandbox srcdoc="' . e($html) . '"></iframe>';
        echo '<details class="msg-text"><summary>Plain-text version</summary><pre>' . e($text) . '</pre></details>';
        echo '<form method="post" action="' . e($action) . '" class="actions msg-send-form">' . csrf_field()
            . '<input type="hidden" name="send_token" value="' . e($draft['token']) . '">'
            . '<button type="submit" name="contact_action" value="send">Send email</button>'
            . '<button type="submit" name="contact_action" value="edit" class="secondary">Edit</button>'
            . '</form></div>';
    } else {
        $tpl = $draft['template'] ?? 'stock';
        $subject = $draft['subject'] ?? order_contact_subject($order);
        $body = $draft['body'] ?? $templates[$tpl][1];
        echo '<form method="post" action="' . e($action) . '" class="edit contact-form" id="contact-form">' . csrf_field();
        echo '<label>Start from <select name="template" id="contact-template">';
        foreach ($templates as $k => [$label]) {
            echo '<option value="' . e($k) . '"' . ($k === $tpl ? ' selected' : '') . '>' . e($label) . '</option>';
        }
        echo '</select></label>';
        echo '<p class="contact-replace" id="contact-replace" hidden>Replace what you typed with this template? '
            . '<button type="button" id="contact-replace-yes">Replace</button> <button type="button" class="secondary" id="contact-replace-no">Keep my text</button></p>';
        echo '<label>To <input value="' . e($order['email']) . '" readonly></label>';
        echo '<label>Subject <input name="subject" id="contact-subject" maxlength="200" value="' . e($subject) . '" required></label>';
        echo '<label>Message <textarea name="body" id="contact-body" rows="10" maxlength="10000" required>' . e($body) . '</textarea>'
            . '<small class="muted-note">Plain text. Replace anything in [brackets]. The store signature is added at the end.</small></label>';
        echo '<div class="actions"><button type="submit" name="contact_action" value="preview">Preview email</button></div>';
        echo '</form>';
        $tplJson = [];
        foreach ($templates as $k => [, $text]) {
            $tplJson[$k] = $text;
        }
        echo '<script>(function () {'
            . 'var T = ' . json_encode($tplJson, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
            . 'var sel = document.getElementById("contact-template"), body = document.getElementById("contact-body");'
            . 'var ask = document.getElementById("contact-replace"), last = sel.value;'
            . 'function clean(v) { return v.replace(/\r\n/g, "\n").trim(); }'
            . 'function edited() { var v = clean(body.value); if (v === "") { return false; } for (var k in T) { if (clean(T[k]) === v) { return false; } } return true; }'
            . 'sel.addEventListener("change", function () { if (edited()) { ask.hidden = false; return; } body.value = T[sel.value]; last = sel.value; });'
            . 'document.getElementById("contact-replace-yes").addEventListener("click", function () { body.value = T[sel.value]; last = sel.value; ask.hidden = true; body.focus(); });'
            . 'document.getElementById("contact-replace-no").addEventListener("click", function () { sel.value = last; ask.hidden = true; });'
            . '})();</script>';
    }

    $history = order_messages_for($id);
    if ($history) {
        echo '<h3>Sent from this page</h3><ul class="msg-history">';
        foreach ($history as $m) {
            $body = (string)$m['body'];
            $lines = preg_split('/\R/u', trim($body));
            $short = implode("\n", array_slice($lines, 0, 3));
            $more = count($lines) > 3;
            echo '<li class="msg-item' . ((int)$m['sent_ok'] ? '' : ' failed') . '">'
                . '<div class="msg-meta"><strong>' . e($m['subject']) . '</strong>'
                . '<span>' . e(date('M j, Y g:ia', strtotime((string)$m['created_at']))) . ' &middot; '
                . ((int)$m['sent_ok'] ? '<span class="msg-ok">Sent</span>' : '<span class="flag">Failed</span>' . ($m['error'] ? ' ' . e($m['error']) : ''))
                . '</span></div>';
            if ($more) {
                echo '<details class="msg-body"><summary><span class="msg-short">' . nl2br(e($short), false) . '</span> <span class="msg-more" aria-hidden="true"></span></summary>'
                    . '<div class="msg-full">' . nl2br(e(trim($body)), false) . '</div></details>';
            } else {
                echo '<div class="msg-body">' . nl2br(e(trim($body)), false) . '</div>';
            }
            echo '</li>';
        }
        echo '</ul>';
    }
    echo '</section>';
}
