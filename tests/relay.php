<?php
/** Standalone checks for relay token lifecycle and bounded message validation. */
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
define('MB_IN_BYTES', 1048576);
class WP_REST_Server { const CREATABLE = 'POST'; }
class WP_Error {
    private $code;
    public function __construct($code, $message, $data = array()) { $this->code = $code; }
    public function get_error_code() { return $this->code; }
    public function get_error_data() { return array('status' => 400); }
}
class TestRelayRequest {
    private $authorization;
    private $messages;
    public function __construct($authorization) { $this->authorization = $authorization; }
    public function get_header($name) { return $name === 'authorization' ? $this->authorization : ''; }
    public function get_body() { return json_encode(array('messages' => $this->messages ?: array(array('role' => 'user', 'content' => 'Hello')))); }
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
function as329_rai_get_api_key() { return 'test-only-upstream-key'; }
function as329_rai_request($path, $key, $payload, $source) {
    $GLOBALS['relay_upstream'] = compact('path', 'key', 'payload', 'source');
    return array('choices' => array(array('message' => array('content' => 'Hello back'))));
}
function rest_ensure_response($data) { return $data; }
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
check(($response['choices'][0]['message']['content'] ?? '') === 'Hello back', 'Relay should return chat text');
check($GLOBALS['relay_upstream']['path'] === 'chat/completions', 'Relay must use only the chat endpoint');
check($GLOBALS['relay_upstream']['source'] === 'relay', 'Relay source must be logged');
check($GLOBALS['relay_upstream']['payload']['stream'] === false, 'Relay must not stream');
echo "Relay token and message checks passed.\n";
