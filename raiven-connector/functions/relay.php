<?php
/** Token-authenticated, client-neutral chat relay for the configured rAIven connection. */
if (!defined('ABSPATH')) { exit; }

define('AS329_RAI_RELAY_TOKENS_OPTION', 'as329_rai_relay_tokens');

function as329_rai_relay_tokens() {
    $tokens = get_option(AS329_RAI_RELAY_TOKENS_OPTION, array());
    return is_array($tokens) ? $tokens : array();
}

function as329_rai_relay_create_token($name) {
    $name = substr(sanitize_text_field($name), 0, 80);
    if ($name === '') { $name = 'API client'; }
    $id = bin2hex(random_bytes(8));
    $secret = bin2hex(random_bytes(32));
    $token = 'rair_' . $id . '_' . $secret;
    $tokens = as329_rai_relay_tokens();
    $tokens[$id] = array(
        'name' => $name,
        'hash' => hash_hmac('sha256', $token, wp_salt('auth')),
        'created' => time(),
    );
    update_option(AS329_RAI_RELAY_TOKENS_OPTION, $tokens, false);
    return $token;
}

function as329_rai_relay_revoke_token($id) {
    $tokens = as329_rai_relay_tokens();
    if (!isset($tokens[$id])) { return false; }
    unset($tokens[$id]);
    update_option(AS329_RAI_RELAY_TOKENS_OPTION, $tokens, false);
    return true;
}

function as329_rai_relay_authorized_token($request) {
    $header = $request->get_header('authorization');
    if (!is_string($header) || !preg_match('/^Bearer (rair_([a-f0-9]{16})_[a-f0-9]{64})$/D', trim($header), $matches)) {
        return '';
    }
    $tokens = as329_rai_relay_tokens();
    $record = $tokens[$matches[2]] ?? null;
    if (!is_array($record) || !is_string($record['hash'] ?? null)) { return ''; }
    $hash = hash_hmac('sha256', $matches[1], wp_salt('auth'));
    return hash_equals($record['hash'], $hash) ? $matches[2] : '';
}

add_action('rest_api_init', 'as329_rai_relay_register_route');
function as329_rai_relay_register_route() {
    register_rest_route('as329-rai/v1', '/relay/chat', array(
        'methods' => WP_REST_Server::CREATABLE,
        'callback' => 'as329_rai_relay_chat',
        'permission_callback' => 'as329_rai_relay_permission',
    ));
}

function as329_rai_relay_permission($request) {
    $id = as329_rai_relay_authorized_token($request);
    if ($id === '') {
        // Record the rejection without storing an untrusted body or credential.
        $entry = as329_rai_exchange_start('relay inbound', 'POST', rest_url('as329-rai/v1/relay/chat'), array('client' => 'unauthorized'));
        as329_rai_exchange_finish($entry, 401, array('code' => 'raiven_relay_unauthorized'), 'An active relay token is required.');
        return new WP_Error('raiven_relay_unauthorized', 'An active relay token is required.', array('status' => 401));
    }
    return true;
}

function as329_rai_relay_validate_messages($messages) {
    if (!is_array($messages) || !$messages || count($messages) > 24 || array_keys($messages) !== range(0, count($messages) - 1)) {
        return new WP_Error('raiven_relay_messages', 'Send between 1 and 24 messages.', array('status' => 400));
    }
    $validated = array();
    $images = 0;
    foreach ($messages as $message) {
        if (!is_array($message) || !in_array($message['role'] ?? '', array('system', 'user', 'assistant'), true)) {
            return new WP_Error('raiven_relay_role', 'A message has an invalid role.', array('status' => 400));
        }
        $content = $message['content'] ?? null;
        if (is_string($content)) {
            if ($content === '' || strlen($content) > 120000) {
                return new WP_Error('raiven_relay_content', 'A message is empty or too long.', array('status' => 400));
            }
        } elseif (is_array($content) && $content && count($content) <= 5 && array_keys($content) === range(0, count($content) - 1)) {
            $parts = array();
            foreach ($content as $part) {
                if (!is_array($part)) { return new WP_Error('raiven_relay_content', 'Invalid message content.', array('status' => 400)); }
                if (($part['type'] ?? '') === 'text' && is_string($part['text'] ?? null) && $part['text'] !== '' && strlen($part['text']) <= 120000) {
                    $parts[] = array('type' => 'text', 'text' => $part['text']);
                } elseif (($part['type'] ?? '') === 'image_url' && is_array($part['image_url'] ?? null)
                    && is_string($part['image_url']['url'] ?? null)
                    && strlen($part['image_url']['url']) <= 4500000
                    && preg_match('#^data:image/(?:png|jpeg|webp);base64,[A-Za-z0-9+/]+={0,2}$#D', $part['image_url']['url'])) {
                    ++$images;
                    $parts[] = array('type' => 'image_url', 'image_url' => array('url' => $part['image_url']['url']));
                } else {
                    return new WP_Error('raiven_relay_content', 'Invalid message content.', array('status' => 400));
                }
            }
            $content = $parts;
        } else {
            return new WP_Error('raiven_relay_content', 'Invalid message content.', array('status' => 400));
        }
        if ($images > 2) { return new WP_Error('raiven_relay_images', 'Send at most two images.', array('status' => 400)); }
        $validated[] = array('role' => $message['role'], 'content' => $content);
    }
    return $validated;
}

function as329_rai_relay_chat($request) {
    $id = as329_rai_relay_authorized_token($request);
    $body = $request->get_body();
    $data = strlen($body) <= 6 * MB_IN_BYTES ? $request->get_json_params() : null;
    $tokens = as329_rai_relay_tokens();
    $payload = array(
        'client' => $tokens[$id]['name'] ?? 'API client',
        'body_bytes' => strlen($body),
        'request' => is_array($data) ? $data : '(Invalid or oversized JSON)',
    );
    $authorization = $request->get_header('authorization');
    $secret = is_string($authorization) && strpos($authorization, 'Bearer ') === 0 ? substr($authorization, 7) : '';
    $entry = as329_rai_exchange_start('relay inbound', 'POST', rest_url('as329-rai/v1/relay/chat'), $payload, array($secret));
    try {
        $result = as329_rai_relay_chat_process($request);
        if (is_wp_error($result)) {
            $status = (int) (($result->get_error_data() ?: array())['status'] ?? 500);
            as329_rai_exchange_finish($entry, $status, array('code' => $result->get_error_code()), $result->get_error_message());
        } else {
            as329_rai_exchange_finish($entry, 200, is_object($result) && method_exists($result, 'get_data') ? $result->get_data() : $result);
        }
        return $result;
    } catch (Throwable $exception) {
        as329_rai_exchange_finish($entry, 500, array('code' => 'raiven_relay_exception'), 'Relay request failed.');
        throw $exception;
    }
}

function as329_rai_relay_chat_process($request) {
    if (strlen($request->get_body()) > 6 * MB_IN_BYTES) {
        return new WP_Error('raiven_relay_size', 'Request exceeds 6 MB.', array('status' => 413));
    }
    $data = $request->get_json_params();
    $messages = as329_rai_relay_validate_messages(is_array($data) ? ($data['messages'] ?? null) : null);
    if (is_wp_error($messages)) { return $messages; }
    $id = as329_rai_relay_authorized_token($request);
    $rate_key = 'as329_rai_relay_' . hash('sha256', $id . '|' . floor(time() / 60));
    $used = (int) get_transient($rate_key);
    if ($used >= 30) {
        return new WP_Error('raiven_relay_rate', 'Relay request limit reached. Try again in a minute.', array('status' => 429));
    }
    set_transient($rate_key, $used + 1, 2 * MINUTE_IN_SECONDS);
    $key = as329_rai_get_api_key();
    if ($key === '') {
        return new WP_Error('raiven_relay_unavailable', 'The rAIven connection is not configured on this site.', array('status' => 503));
    }
    $payload = array('messages' => $messages, 'stream' => false, 'temperature' => 0.45, 'max_tokens' => 1400);
    $result = as329_rai_request('chat/completions', $key, $payload, 'relay');
    if (is_wp_error($result)) {
        $status = (int) (($result->get_error_data() ?: array())['status'] ?? 502);
        return new WP_Error('raiven_relay_upstream', $result->get_error_message(), array('status' => $status >= 400 && $status <= 599 ? $status : 502));
    }
    $content = $result['choices'][0]['message']['content'] ?? null;
    if (!is_string($content) || trim($content) === '') {
        return new WP_Error('raiven_relay_response', 'rAIven returned no text.', array('status' => 502));
    }
    return rest_ensure_response(array('choices' => array(array('message' => array('content' => $content)))));
}

add_action('admin_menu', 'as329_rai_relay_admin_menu');
function as329_rai_relay_admin_menu() {
    add_submenu_page('edit.php?post_type=' . AS329_RAI_POST_TYPE, 'Relay access', 'Relay access', 'manage_options', 'as329-rai-relay', 'as329_rai_relay_admin_page');
}

function as329_rai_relay_admin_page() {
    if (!current_user_can('manage_options')) { wp_die('Not allowed.', '', array('response' => 403)); }
    $issued = '';
    $notice = '';
    if (isset($_POST['as329_rai_relay_action'])) {
        check_admin_referer('as329_rai_relay_manage');
        $action = is_string($_POST['as329_rai_relay_action']) ? sanitize_key(wp_unslash($_POST['as329_rai_relay_action'])) : '';
        if ($action === 'create') {
            $name = isset($_POST['as329_rai_relay_name']) && is_string($_POST['as329_rai_relay_name'])
                ? wp_unslash($_POST['as329_rai_relay_name']) : '';
            $issued = as329_rai_relay_create_token($name);
            $notice = 'Token created. Copy it now; it cannot be shown again.';
        } elseif ($action === 'revoke') {
            $id = isset($_POST['as329_rai_relay_id']) && is_string($_POST['as329_rai_relay_id'])
                ? sanitize_key(wp_unslash($_POST['as329_rai_relay_id'])) : '';
            $notice = as329_rai_relay_revoke_token($id) ? 'Token revoked.' : 'Token not found.';
        }
    }
    echo '<div class="wrap"><h1>rAIven relay access</h1>';
    echo '<p>Any client with an active relay token can send chat requests through this WordPress site. The rAIven API key stays on the server. Tokens can be revoked here.</p>';
    echo '<p><code>' . esc_html(rest_url('as329-rai/v1/relay/chat')) . '</code></p>';
    if ($notice !== '') { echo '<div class="notice notice-info"><p>' . esc_html($notice) . '</p></div>'; }
    if ($issued !== '') {
        echo '<p><strong>New token — copy now</strong></p>';
        echo '<pre id="as329-rai-issued-token" class="code" style="padding:12px;background:#fff;border:1px solid #8c8f94;white-space:pre-wrap;overflow-wrap:anywhere;user-select:all"><code>' . esc_html($issued) . '</code></pre>';
    }
    echo '<h2>Create token</h2><form method="post">';
    wp_nonce_field('as329_rai_relay_manage');
    echo '<p><label for="as329-rai-relay-name">Client name</label></p>';
    echo '<p><input id="as329-rai-relay-name" name="as329_rai_relay_name" type="text" class="regular-text" maxlength="80" required></p>';
    echo '<input type="hidden" name="as329_rai_relay_action" value="create">';
    submit_button('Create token');
    echo '</form><h2>Active tokens</h2>';
    $tokens = as329_rai_relay_tokens();
    if (!$tokens) { echo '<p>No active tokens.</p>'; }
    else {
        echo '<table class="widefat striped"><thead><tr><th>Client</th><th>Created</th><th>Action</th></tr></thead><tbody>';
        foreach ($tokens as $id => $record) {
            echo '<tr><td>' . esc_html($record['name'] ?? 'API client') . '</td><td>' . esc_html(wp_date('Y-m-d H:i', (int) ($record['created'] ?? 0))) . '</td><td>';
            echo '<form method="post">';
            wp_nonce_field('as329_rai_relay_manage');
            echo '<input type="hidden" name="as329_rai_relay_action" value="revoke">';
            echo '<input type="hidden" name="as329_rai_relay_id" value="' . esc_attr($id) . '">';
            submit_button('Revoke', 'delete', 'submit', false);
            echo '</form></td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div>';
}
