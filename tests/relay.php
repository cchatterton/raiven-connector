<?php
/** Standalone checks for relay token lifecycle and bounded message validation. */
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('MB_IN_BYTES', 1048576);
class WP_REST_Server { const CREATABLE = 'POST'; }
class WP_Error {
    private $code;
    private $message;
    private $data;
    public function __construct($code, $message, $data = array()) { $this->code = $code; $this->message = $message; $this->data = $data; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
    public function get_error_data() { return $this->data; }
}
class TestRelayRequest {
    private $authorization;
    private $messages;
    public function __construct($authorization, $messages = null) { $this->authorization = $authorization; $this->messages = $messages; }
    public function get_header($name) { return $name === 'authorization' ? $this->authorization : ''; }
    public function get_body() { return json_encode(array('messages' => $this->messages === null ? array(array('role' => 'user', 'content' => 'Hello')) : $this->messages)); }
    public function get_json_params() { return json_decode($this->get_body(), true); }
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function add_action() {}
function get_option($name, $default = null) { return $GLOBALS['relay_options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null) { $GLOBALS['relay_options'][$name] = $value; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function wp_salt($scheme) { return 'test-only-salt'; }
function get_transient($key) { return $GLOBALS['relay_transients'][$key] ?? false; }
function set_transient($key, $value, $expiry) { $GLOBALS['relay_transients'][$key] = $value; }
function as329_rai_get_api_key() { return empty($GLOBALS['relay_key_missing']) ? 'test-only-upstream-key' : ''; }
function as329_rai_request($path, $key, $payload, $source) {
    $GLOBALS['relay_upstream'] = compact('path', 'key', 'payload', 'source');
    return array('choices' => array(array('message' => array('content' => 'Hello back'))));
}
class TestRelayResponse {
    private $data;
    public function __construct($data) { $this->data = $data; }
    public function get_data() { return $this->data; }
}
function rest_ensure_response($data) { return new TestRelayResponse($data); }
function as329_rai_exchange_start($source, $method, $url, $payload, $secrets = array()) {
    $GLOBALS['relay_logs'][] = array('source' => $source, 'method' => $method, 'url' => $url, 'payload' => $payload, 'secrets' => $secrets);
    return count($GLOBALS['relay_logs']) - 1;
}
function as329_rai_exchange_finish($entry, $code, $body, $error = '') {
    $GLOBALS['relay_logs'][$entry]['code'] = $code;
    $GLOBALS['relay_logs'][$entry]['body'] = $body;
    $GLOBALS['relay_logs'][$entry]['error'] = $error;
}
function current_user_can($capability) { return $capability === 'manage_options'; }
function check_admin_referer($action) { return true; }
function wp_unslash($value) { return $value; }
function sanitize_key($value) { return (string) $value; }
function rest_url($path) { return 'https://example.test/wp-json/' . $path; }
function esc_html($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
function esc_attr($value) { return esc_html($value); }
function wp_nonce_field($action) { return ''; }
function submit_button($label, $type = '', $name = '', $wrap = true) { return ''; }
function wp_date($format, $timestamp) { return gmdate($format, $timestamp); }
function check($condition, $message) { if (!$condition) { throw new RuntimeException($message); } }

require dirname(__DIR__) . '/raiven-connector/functions/relay.php';

$first = as329_rai_relay_create_token('Ally');
$second = as329_rai_relay_create_token('Other client');
check($first !== $second, 'Tokens must differ');
check(count(as329_rai_relay_tokens()) === 2, 'Both tokens should be active');
check(strpos(serialize(as329_rai_relay_tokens()), $first) === false, 'Plain token must not be stored');
check(as329_rai_relay_authorized_token(new TestRelayRequest('Bearer ' . $first)) !== '', 'First token should work');
check(as329_rai_relay_authorized_token(new TestRelayRequest('Bearer ' . $second)) !== '', 'Second token should work');
check(as329_rai_relay_authorized_token(new TestRelayRequest('Bearer ' . $first . '0')) === '', 'Changed token must fail');

$first_id = substr(explode('_', $first)[1], 0, 16);
check(as329_rai_relay_revoke_token($first_id), 'Revocation should succeed');
check(as329_rai_relay_authorized_token(new TestRelayRequest('Bearer ' . $first)) === '', 'Revoked token must fail');
check(as329_rai_relay_authorized_token(new TestRelayRequest('Bearer ' . $second)) !== '', 'Other active token must remain valid');
check(is_wp_error(as329_rai_relay_permission(new TestRelayRequest('Bearer invalid'))), 'Invalid token must be rejected');
check(end($GLOBALS['relay_logs'])['code'] === 401, 'Rejected API request must be logged');
check(!isset(end($GLOBALS['relay_logs'])['payload']['request']), 'Rejected request body must not be logged');

$valid = as329_rai_relay_validate_messages(array(array('role' => 'user', 'content' => 'Hello')));
check(is_array($valid) && $valid[0]['content'] === 'Hello', 'Plain chat must pass');
$bad_role = as329_rai_relay_validate_messages(array(array('role' => 'tool', 'content' => 'Hello')));
check(is_wp_error($bad_role), 'Unexpected role must fail');
$bad_image = as329_rai_relay_validate_messages(array(array('role' => 'user', 'content' => array(
    array('type' => 'image_url', 'image_url' => array('url' => 'https://example.com/image.png')),
))));
check(is_wp_error($bad_image), 'Remote image URLs must fail');
$valid_image = as329_rai_relay_validate_messages(array(array('role' => 'user', 'content' => array(
    array('type' => 'text', 'text' => 'Review this'),
    array('type' => 'image_url', 'image_url' => array('url' => 'data:image/png;base64,aGVsbG8=')),
))));
check(is_array($valid_image), 'Bounded data image must pass');
$response = as329_rai_relay_chat(new TestRelayRequest('Bearer ' . $second));
check(($response->get_data()['choices'][0]['message']['content'] ?? '') === 'Hello back', 'Relay should return chat text');
check(end($GLOBALS['relay_logs'])['code'] === 200, 'Successful API request must be logged');
check(end($GLOBALS['relay_logs'])['source'] === 'relay inbound', 'Inbound log source must be clear');
check(is_array(end($GLOBALS['relay_logs'])['body']), 'Successful REST response data must be loggable');
$invalid = as329_rai_relay_chat(new TestRelayRequest('Bearer ' . $second, array()));
check(is_wp_error($invalid) && $invalid->get_error_code() === 'raiven_relay_messages', 'Empty message list must fail');
check(end($GLOBALS['relay_logs'])['code'] === 400, 'Invalid API request must be logged');
$GLOBALS['relay_key_missing'] = true;
$unavailable = as329_rai_relay_chat(new TestRelayRequest('Bearer ' . $second));
check(is_wp_error($unavailable) && $unavailable->get_error_code() === 'raiven_relay_unavailable', 'Missing upstream key must fail');
check(end($GLOBALS['relay_logs'])['code'] === 503, 'Missing upstream key must appear in logs');
$GLOBALS['relay_key_missing'] = false;
check($GLOBALS['relay_upstream']['path'] === 'chat/completions', 'Relay must use only the chat endpoint');
check($GLOBALS['relay_upstream']['source'] === 'relay', 'Relay source must be logged');
check($GLOBALS['relay_upstream']['payload']['stream'] === false, 'Relay must not stream');
$_POST = array('as329_rai_relay_action' => 'create', 'as329_rai_relay_name' => 'Display test');
ob_start();
as329_rai_relay_admin_page();
$admin_html = ob_get_clean();
check(strpos($admin_html, '<pre id="as329-rai-issued-token"') !== false, 'New token must be displayed as text');
check(strpos($admin_html, '<input id="as329-rai-issued-token"') === false, 'New token must not use an autofillable input');
check(preg_match('/rair_[a-f0-9]{16}_[a-f0-9]{64}/', $admin_html) === 1, 'Full token must be visible');
echo "Relay token and message checks passed.\n";
