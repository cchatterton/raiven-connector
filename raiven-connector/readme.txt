=== rAIven Connector ===
Contributors:
Tags: ai, connector, chat, alphasys
Requires at least: 7.0
Tested up to: 7.0
Stable tag: 0.3.6
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect rAIven to the native WordPress AI Client, with an administrator chat console and GitHub updates.

== Description ==

rAIven Connector is an AlphaSys plugin. It registers rAIven in Settings > Connectors and exposes authenticated text models to the native WordPress AI Client.

The administrator console provides automatic model selection and response settings, private saved conversations and optional memory from your own previous sessions. New installations start with memory disabled. Existing POC installations retain their memory behaviour and saved data.

Administrators can manage transcripts. Only a session's author can continue it in the console or include it in memory retrieval. Editor and author roles cannot access the session post type.

Administrators can create and revoke client-neutral relay tokens under rAIven > Relay access. Any holder of an active token can POST bounded chat messages to /wp-json/as329-rai/v1/relay/chat without a WordPress login. The token is shown only when created; WordPress stores a hash. The relay uses the site's configured rAIven key, and its prompts and responses appear in the administrator exchange logs for 10 days. Treat relay tokens as credentials and revoke any that are copied outside their intended client.

Updates are delivered through the WordPress Plugins screen from the public GitHub release at https://github.com/cchatterton/raiven-connector.

Live generation verified with the service default and qwen3.8-flash-next-nvfp4. Some advertised models have no active endpoint. Both the console and native WordPress AI Client use the service default, ignoring discovered or previously saved model IDs when sending chat requests.

== Installation ==

1. Download raiven-connector.zip from the GitHub release.
2. Upload it through Plugins > Add Plugin > Upload Plugin, or replace the existing raiven-connector plugin with the ZIP.
3. Activate the plugin on WordPress 7.0 or later with PHP 7.4 or later.
4. Add your rAIven key in Settings > Connectors. RAIVEN_API_KEY may also be supplied as an environment variable or PHP constant.
5. Open rAIven > Live Chat, send a message; the service selects its default model.
6. To connect an external client, open rAIven > Relay access, create a named token, copy it once, and send it as an Authorization: Bearer header to the relay endpoint.

== Frequently Asked Questions ==

= What is stored in Logs? =

All outgoing connector requests and responses, including native AI Client calls from other plugins, are stored in a per-site custom database table for 10 days. Administrators can inspect payloads, HTTP status, timing and source under rAIven > Logs. Headers and API credentials are excluded/redacted. Bodies are limited to 2 MiB with a truncation marker. Cached lookups do not make requests and are not logged. Logging starts with this update. Automatic deletion runs with WordPress scheduled tasks and connector/admin activity; inactive sites wait until activity resumes. Deactivation/uninstall retains the table and stops cleanup. Logs contain prompts and responses and are visible to site administrators.


= Where is my API key stored? =
In the native WordPress connector option, unless supplied by environment variable or constant. Keys are never included in the chat UI, transcripts or GitHub requests.

= Are existing POC settings and chats migrated? =
The plugin keeps the original settings option, provider ID, session post type and meta keys. Install it as an update to the same plugin folder. Do not activate a second renamed copy alongside the POC.

= What does memory do? =
It sends saved transcripts for indexing in a WordPress scheduled task, identifies entities in new prompts and sends matching excerpts from the current user's own previous sessions. Disable it in Chat settings to stop new indexing and retrieval. Existing indexes remain stored. WP-Cron must run for indexing.

= What happens when I uninstall? =
Settings, credentials and saved transcripts are retained. Administrators can trash sessions in the rAIven list. Manage or disconnect the API key through Settings > Connectors.

= Does this stream responses or generate images? =
This release supports non-streaming text generation and conversation history. It does not advertise image, audio or tool-calling capabilities.

== External services ==

rAIven (AlphaSys): https://raiven.alphasys.com/
The configured HTTPS endpoint receives your API key to list models and validate credentials. On generation it receives your prompt, conversation history and response parameters (plus a model ID when supplied by a native AI Client caller). With memory enabled it also receives transcripts for indexing, new prompts for entity extraction and matching excerpts from your own previous sessions. Other plugins using the native provider control their own prompts and generation options.
Privacy: https://alphasys.com.au/privacy-policy/
Service terms are supplied with your rAIven account agreement. No public rAIven-specific terms URL was verified for this release; obtain the applicable terms from AlphaSys at https://alphasys.com.au/contact/ before enabling the service. A custom endpoint has its own applicable terms and privacy policy.

GitHub: https://github.com/cchatterton/raiven-connector
AS Update Controller retrieves the aggregate catalogue during explicit or scheduled checks and downloads the ZIP when an administrator installs an update. This plugin performs no independent update discovery. GitHub receives normal HTTP connection metadata and the plugin version; rAIven credentials and chats are not sent.
Terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
Privacy: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

== Changelog ==

= 0.3.6 =
* Log incoming relay API requests, including rejected requests and missing upstream configuration, alongside outgoing rAIven exchanges.

= 0.3.5 =
* Display newly created relay tokens as selectable text so browser autofill cannot replace them with a verification code.

= 0.3.4 =
* Add a client-neutral, token-authenticated REST chat relay and administrator token creation and revocation.

= 0.3.3 =
* Use the rAIven service default for native WordPress AI Client generation, avoiding discovered models without an active endpoint.


= 0.3.2 =
* Increased generation requests from a 60-second timeout to 120 seconds for both native AI Client and direct connector calls. Model discovery remains at 15 seconds.

= 0.3.1 =
* Migrate update discovery to AS Update Controller. Preserve feature settings and plugin identity.
* Match WordPress 7.0 / PHP 7.4 requirements.

= 0.3.0 =
* Added rAIven > Logs for all outgoing connector exchanges, including native AI Client generation, model discovery, chat and memory. Logs use a per-site custom database table with 10-day retention, paginated request/response details, HTTP status and timing. API credentials are redacted; administrators alone can view logs. Bodies are capped at 2 MiB with an explicit truncation marker.

= 0.2.2 =
* Locked console model selection to the service default and prevented application errors being replaced by hosting HTTP 502 pages.

= 0.2.1 =
* Added rAIven default model selection, clearer key status, and actionable model and HTTP error messages.

= 0.2.1 =
* Native credential validation, model caching and bounded HTTPS requests.
* AlphaSys admin console with version watermark, responsive controls and accessible feedback.
* Private sessions, owner-scoped memory, retained drafts and background indexing.
* GitHub updates, release packaging and documentation.

= 0.1 =
* Initial proof of concept.

== Upgrade Notice ==

= 0.2.1 =
Requires WordPress 7.0+. Existing settings and chats are retained. Transcript access now requires manage_options. Chat continuation and memory are restricted to the session author.
