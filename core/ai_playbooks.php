<?php
/**
 * AI playbooks — structured workflows for complex multi-step tasks.
 * Playbooks are loaded on demand via read_birkly_docs; summaries are injected into the system prompt.
 */

/**
 * Core playbook topics. Plugin-domain playbooks are discovered from the docs shelf.
 *
 * @return array<string, array{title: string, topic: string, summary: string, triggers: string, category: string}>
 */
function birkly_ai_core_playbook_catalog(): array
{
    return [
        'playbooks-index' => [
            'title' => 'Playbook master index & decision tree',
            'topic' => 'playbooks-index',
            'summary' => 'Which playbook to read for any task; feature map and practical tips.',
            'triggers' => 'where to start, what playbook, complex task, not sure how',
            'category' => 'Meta',
        ],
        'ai-quality-guide' => [
            'title' => 'AI output quality guide',
            'topic' => 'ai-quality-guide',
            'summary' => 'Golden rules, checklists, failure modes, cross-links — read when unsure.',
            'triggers' => 'how to build, best practice, quality, checklist, why failed',
            'category' => 'Meta',
        ],
        'fieldtypes' => [
            'title' => 'Field types reference',
            'topic' => 'fieldtypes',
            'summary' => 'Schema field types, JSON examples, common mistakes (editor vs richtext).',
            'triggers' => 'field type, fieldtypes, schema type, image field, editor field',
            'category' => 'Core CMS',
        ],
        'fieldtype-qa' => [
            'title' => 'Fieldtype storefront QA',
            'topic' => 'fieldtype-qa',
            'summary' => 'End-to-end QA collection, shelf templates, seed data, SSR cache, deploy checklist.',
            'triggers' => 'fieldtype qa, field type regression, storefront qa, media_img, dynamicitems_html, test all fieldtypes',
            'category' => 'Core CMS',
        ],
        'collection-groups' => [
            'title' => 'Collection sidebar groups',
            'topic' => 'collection-groups',
            'summary' => 'list/save collection groups for admin Content sidebar organization.',
            'triggers' => 'collection group, sidebar group, reorder collections, organize collections',
            'category' => 'Core CMS',
        ],
        'content-model' => [
            'title' => 'Collections, entries & schema',
            'topic' => 'content-model',
            'summary' => 'Create collections, fields, entries, publishing, slug rules.',
            'triggers' => 'collection, entry, schema, fields, blog, content type',
            'category' => 'Core CMS',
        ],
        'site-building' => [
            'title' => 'Website & portfolio builder (project/)',
            'topic' => 'site-building',
            'summary' => 'Plan → schema → entries → HTML/CSS in project/ with Birkly templating.',
            'triggers' => 'website, portfolio, project folder, build a site, landing page',
            'category' => 'Core CMS',
        ],
        'web-project-patterns' => [
            'title' => 'Web project patterns — content model, list/detail, wiring',
            'topic' => 'web-project-patterns',
            'summary' => 'Flexible principles for any site: page types, schema decisions, CMS-to-HTML wiring, common bugs.',
            'triggers' => 'detail page, raw templating, birkly-client, collection fields, list page, portfolio, blog, wiring',
            'category' => 'Core CMS',
        ],
        'templating' => [
            'title' => 'Client templating language',
            'topic' => 'templating',
            'summary' => 'Loops, ordered by, dates format, {from…get}, regions, phantoms vs {entry for}.',
            'triggers' => 'template syntax, {for each entry}, ordered by, created_at format, birkly-region, display collection on site',
            'category' => 'Core CMS',
        ],
        'public-forms' => [
            'title' => 'Public forms & outside submission',
            'topic' => 'public-forms',
            'summary' => 'Contact forms, {entry for}, public_api, newsletter, visitor submissions.',
            'triggers' => 'contact form, public form, submit from website, newsletter signup, external submission',
            'category' => 'Public & forms',
        ],
        'sub-collections' => [
            'title' => 'Sub-collections & nested content',
            'topic' => 'sub-collections',
            'summary' => 'Comments, reviews, line items; nested sub-collections; public_api on sub-entries.',
            'triggers' => 'sub-collection, sub-entry, nested entries, comments on posts',
            'category' => 'Public & forms',
        ],
        'cms-pages' => [
            'title' => 'CMS pages vs project site',
            'topic' => 'cms-pages',
            'summary' => 'When to use create_page vs write_project_file.',
            'triggers' => 'cms page, admin-managed page, create page',
            'category' => 'Core CMS',
        ],
        'media' => [
            'title' => 'Media library',
            'topic' => 'media',
            'summary' => 'Upload, folders, image/gallery fields in entries.',
            'triggers' => 'media, upload image, gallery, media library',
            'category' => 'Core CMS',
        ],
        'content-editor' => [
            'title' => 'Rich text Editor fieldtype',
            'topic' => 'content-editor',
            'summary' => 'HTML tables, grids, safe updates to editor fields.',
            'triggers' => 'editor field, rich text, content editor, html article',
            'category' => 'Core CMS',
        ],
        'agent-guide' => [
            'title' => 'Agent Guide — Guide · Tools · Publish',
            'topic' => 'agent-guide',
            'summary' => 'Sources, claims, publish /.well-known/agent-guide.json, /llms.txt, unpublish, MCP read + admin actions.',
            'triggers' => 'agent guide, brand context, ai presence, well-known, llms.txt, unpublish',
            'category' => 'AI & integration',
        ],
        'webmcp-tools' => [
            'title' => 'Website tools (WebMCP)',
            'topic' => 'webmcp-tools',
            'summary' => 'Agent Guide Tools tab — visitor browser actions, form allowlist, birkly-webmcp.js.',
            'triggers' => 'webmcp, website tools, agent guide tools, model context, visitor ai',
            'category' => 'AI & integration',
        ],
        'mcp-setup' => [
            'title' => 'Connect Claude / ChatGPT / Cursor (MCP)',
            'topic' => 'mcp-setup',
            'summary' => 'Personal connector URL, OAuth, service agents, MCP resources.',
            'triggers' => 'mcp, connect claude, connect cursor, connect chatgpt, connector url',
            'category' => 'AI & integration',
        ],
        'mcp-capabilities' => [
            'title' => 'MCP tool capabilities & plugin tools',
            'topic' => 'mcp-capabilities',
            'summary' => 'What MCP can do: core tools, plugin tools, allow_public_read, fieldtype picks.',
            'triggers' => 'mcp tools, what can you do, plugin tools, allow public read, commerce tools',
            'category' => 'AI & integration',
        ],
        'mcp-direct-execution' => [
            'title' => 'MCP direct execution (no scripting)',
            'topic' => 'mcp-direct-execution',
            'summary' => 'Use MCP tools/call for writes; no shell/PHP/curl harnesses or content/ file edits for tenant work.',
            'triggers' => 'mcp direct, stop scripting, seed script, harness, curl loop, edit json files, token waste',
            'category' => 'AI & integration',
        ],
        'mcp-qa' => [
            'title' => 'MCP full-tool QA',
            'topic' => 'mcp-qa',
            'summary' => 'Audit inbound MCP tools, admin actions, analytics via cms_admin_action, harness pages, cms_mcp_admin_test.',
            'triggers' => 'mcp qa, mcp audit, full tool audit, cms_admin_search, analytics.data, mcp-qa matrix',
            'category' => 'AI & integration',
        ],
        'mcp-troubleshooting' => [
            'title' => 'MCP connection troubleshooting',
            'topic' => 'mcp-troubleshooting',
            'summary' => 'OAuth failures, stale tools/list, two approval channels, permission denied, upgrade reconnect.',
            'triggers' => 'mcp troubleshoot, oauth failed, permission denied, stale tools, reconnect mcp',
            'category' => 'AI & integration',
        ],
        'ai-connections' => [
            'title' => 'Built-in admin AI assistant',
            'topic' => 'ai-connections',
            'summary' => 'API keys, roles, approvals, floating chat.',
            'triggers' => 'built-in assistant, api key, ai connection, approvals tab',
            'category' => 'AI & integration',
        ],
        'plugins-overview' => [
            'title' => 'Plugins & marketplace',
            'topic' => 'plugins-overview',
            'summary' => 'Install, enable, official plugins, dependencies.',
            'triggers' => 'install plugin, marketplace, enable commerce, activate plugin',
            'category' => 'Plugins',
        ],
        'settings-roles' => [
            'title' => 'Settings, roles & permissions',
            'topic' => 'settings-roles',
            'summary' => 'Custom roles, global settings, security.',
            'triggers' => 'role, permission, settings, security',
            'category' => 'Admin',
        ],
    ];
}

/**
 * Core topics plus playbooks registered by active plugins.
 *
 * @return array<string, array{title: string, topic: string, summary: string, triggers: string, category: string}>
 */
function birkly_ai_playbook_catalog(): array
{
    $catalog = birkly_ai_core_playbook_catalog();
    $shelf = __DIR__ . '/plugins/docs_shelf.php';
    if (!function_exists('birkly_plugin_playbook_catalog') && is_file($shelf)) {
        require_once $shelf;
    }
    if (!function_exists('birkly_plugin_playbook_catalog')) {
        return $catalog;
    }
    foreach (birkly_plugin_playbook_catalog() as $topic => $def) {
        if (!isset($catalog[$topic])) {
            $catalog[$topic] = $def;
        }
    }
    return $catalog;
}

/**
 * Core docs topic → file map (playbooks + reference). Checked before plugin ai-context stubs.
 *
 * @return array<string, array{file?: string, path?: string, title: string}>
 */
function birkly_ai_core_docs_topics(): array
{
    $playbook = static fn (string $file, string $title): array => [
        'file' => 'ai/playbooks/' . $file,
        'title' => $title,
    ];

    return [
        'playbooks-index' => $playbook('playbooks-index.md', 'AI playbooks — master index'),
        'ai-quality-guide' => $playbook('ai-quality-guide.md', 'AI output quality guide'),
        'fieldtypes' => $playbook('fieldtypes-playbook.md', 'Field types reference'),
        'fieldtype-qa' => $playbook('fieldtype-qa-playbook.md', 'Fieldtype storefront QA'),
        'collection-groups' => $playbook('collection-groups-playbook.md', 'Collection groups playbook'),
        'content-model' => $playbook('content-model-playbook.md', 'Content model playbook'),
        'public-forms' => $playbook('public-forms-playbook.md', 'Public forms playbook'),
        'sub-collections' => $playbook('sub-collections-playbook.md', 'Sub-collections playbook'),
        'agent-guide' => $playbook('agent-guide-playbook.md', 'Agent Guide playbook'),
        'webmcp-tools' => $playbook('webmcp-tools-playbook.md', 'Website tools (WebMCP) playbook'),
        'mcp-setup' => $playbook('mcp-setup-playbook.md', 'MCP setup playbook'),
        'mcp-capabilities' => $playbook('mcp-capabilities-playbook.md', 'MCP capabilities playbook'),
        'mcp-direct-execution' => $playbook('mcp-direct-execution-playbook.md', 'MCP direct execution playbook'),
        'mcp-qa' => $playbook('mcp-qa-playbook.md', 'MCP full-tool QA'),
        'mcp-troubleshooting' => $playbook('mcp-troubleshooting-playbook.md', 'MCP troubleshooting playbook'),
        'ai-connections' => $playbook('ai-connections-playbook.md', 'Built-in AI assistant playbook'),
        'plugins-overview' => $playbook('plugins-overview-playbook.md', 'Plugins & marketplace playbook'),
        'media' => $playbook('media-playbook.md', 'Media library playbook'),
        'cms-pages' => $playbook('cms-pages-playbook.md', 'CMS pages playbook'),
        'content-editor' => $playbook('content-editor-playbook.md', 'Content Editor playbook'),
        'settings-roles' => $playbook('settings-roles-playbook.md', 'Settings & roles playbook'),
        'site-building' => $playbook('site-building-playbook.md', 'Website & portfolio builder (project/)'),
        'site-delivery' => $playbook('site-delivery-playbook.md', 'Site delivery, routing & multi-domain'),
        'web-project-patterns' => $playbook('web-project-patterns-playbook.md', 'Web project patterns — list/detail, schemas, wiring'),
        'portfolio' => $playbook('site-building-playbook.md', 'Website & portfolio builder (project/)'),
        'templating' => $playbook('templating-playbook.md', 'Client templating language'),
        'template-language-spec' => ['file' => 'TEMPLATE_LANGUAGE_SPEC.md', 'title' => 'Client templating language (full spec)'],
        'admin' => ['file' => 'ai/birkly-context-pack.md', 'title' => 'Admin & platform overview'],
        'plugins' => ['file' => 'client-sites/cms-vendoring.md', 'title' => 'Plugins & client embed'],
        'ai' => ['file' => 'ai/BYOAI-ARCHITECTURE.md', 'title' => 'BYOAI & MCP architecture'],
        'mcp' => $playbook('mcp-setup-playbook.md', 'MCP setup playbook'),
    ];
}

/**
 * MCP doc resources for playbooks (merged into resources/list).
 *
 * @return list<array{uri: string, name: string, description: string, mimeType: string}>
 */
function birkly_ai_playbook_mcp_resources(): array
{
    $out = [];
    foreach (birkly_ai_playbook_catalog() as $def) {
        $topic = $def['topic'];
        $out[] = [
            'uri' => 'birkly://docs/' . $topic,
            'name' => $def['title'],
            'description' => $def['summary'],
            'mimeType' => 'text/markdown',
        ];
    }
    return $out;
}

/**
 * Core playbook topics auto-loaded for website / project builds.
 *
 * @return list<string>
 */
function birkly_ai_core_site_build_topics(): array
{
    return ['web-project-patterns', 'site-building', 'content-model', 'templating'];
}

/**
 * Playbook topics inlined into MCP initialize (inbound only — admin chat uses L2 on intent).
 *
 * @return list<string>
 */
function birkly_ai_mcp_initialize_playbook_topics(): array
{
    return ['mcp-direct-execution'];
}

/**
 * Compact site-build cheat sheet for MCP initialize (full playbooks via read_birkly_docs on demand).
 */
function birkly_ai_mcp_site_build_cheat_sheet(): string
{
    return "SITE BUILD (use MCP tools directly — read_birkly_docs \"site-building\" + \"web-project-patterns\" for depth):\n"
        . "1. get_project_info + list_collections once\n"
        . "2. create_collection / update_collection — full fields[] schema (never [])\n"
        . "3. create_entry — status published\n"
        . "4. write_project_file — index.html, list/detail pages, css/style.css (no project/ prefix on paths)\n"
        . "5. allow_public_read: true for loops; detail page = URL slug context, NO collection loop on detail\n"
        . "6. birkly-client.js on every templated page; {entry for} for public_api forms\n\n";
}

/**
 * Detect playbook topics to auto-load from user message + recent history.
 *
 * @return list<string>
 */
function birkly_ai_detect_playbook_topics(string $message, array $conversationHistory = []): array
{
    $haystack = strtolower($message);
    foreach (array_slice($conversationHistory, -6) as $msg) {
        $haystack .= ' ' . strtolower((string) ($msg['content'] ?? ''));
    }

    $topics = [];

    if (ai_chat_is_project_site_intent($message, $conversationHistory)) {
        $topics = array_merge($topics, birkly_ai_core_site_build_topics());
    }

    $triggerMap = [
        'ai-quality-guide' => '/\b(how (?:do|should)|best practice|quality|checklist|why (?:did|does).*fail|not working)\b/i',
        'fieldtypes' => '/\b(field type|fieldtypes|schema type|editor field|image field|gallery field)\b/i',
        'fieldtype-qa' => '/\b(fieldtype qa|field type qa|storefront qa|test (?:all )?fieldtypes?|fieldtype regression|dynamicitems_html|media_img\()\b/i',
        'collection-groups' => '/\b(collection group|sidebar group|reorder collections|organize collections)\b/i',
        'public-forms' => '/\b(contact form|newsletter|public form|submit from website|visitor submission|validation failed)\b/i',
        'sub-collections' => '/\b(sub-collection|sub-entry|nested entries|comments on posts)\b/i',
        'commerce' => '/\b(shop|e-?commerce|cart|checkout|sell online|online store|product catalog|paid tickets)\b/i',
        'commerce-store-kit' => '/\b(store kit|seed (?:a |the )?(?:store|shop|products)|demo shop|starter (?:shop|store)|build (?:me )?(?:an? )?(?:online )?store|build (?:me )?(?:an? )?shop|set up (?:an? )?(?:online )?store|create (?:an? )?(?:online )?store|products? (?:and|&) checkout)\b/i',
        'cms-pages' => '/\b(cms page|admin-managed page|create page)\b/i',
        'media' => '/\b(media library|upload image|gallery field)\b/i',
        'agent-guide' => '/\b(agent guide|ai presence|well-known|llms\.txt|unpublish agent guide)\b/i',
        'webmcp-tools' => '/\b(webmcp|website tools|agent guide tools|modelcontext|visitor ai helper)\b/i',
        'automation' => '/\b(automation|workflow|webhook|slack notification)\b/i',
        'events' => '/\b(events|rsvp|calendar|tickets)\b/i',
        'user-management' => '/\b(user registration|member registration|member login|site users|logged-in members)\b/i',
        'mcp-setup' => '/\b(mcp|connect claude|connect cursor|connect chatgpt|connector url|model context protocol)\b/i',
        'mcp-capabilities' => '/\b(mcp tools?|what can (?:you|mcp)|plugin tools?|allow_public_read|commerce_list|automation_list)\b/i',
        'mcp-direct-execution' => '/\b(direct execution|seed script|harness script|stop scripting|mcp harness|edit content\/|curl loop|batch script)\b/i',
        'mcp-qa' => '/\b(mcp qa|mcp audit|full[- ]tool audit|cms_admin_search|analytics\.data|mcp-qa|test all mcp)\b/i',
        'mcp-troubleshooting' => '/\b(mcp (?:won\'?t|doesn\'?t) connect|oauth fail|permission denied|stale tools?|reconnect mcp|always allow|approvals? tab.*mcp)\b/i',
        'ai-connections' => '/\b(built-in assistant|ai connection|approvals tab|floating chat)\b/i',
        'plugins-overview' => '/\b(install plugin|install \w+ plugin|marketplace|activate plugin|enable commerce|enable plugin)\b/i',
        'settings-roles' => '/\b(role|permission|settings tab|security settings)\b/i',
        'content-editor' => '/\b(rich text|content editor|editor field|wysiwyg)\b/i',
    ];

    foreach ($triggerMap as $topic => $pattern) {
        if (preg_match($pattern, $haystack)) {
            $topics[] = $topic;
        }
    }

    return array_values(array_unique($topics));
}

/**
 * Whether to inject full playbook text into the system prompt this turn.
 */
function birkly_ai_should_auto_inject_playbooks(string $message, array $conversationHistory = []): bool
{
    $topics = birkly_ai_detect_playbook_topics($message, $conversationHistory);
    $siteCore = birkly_ai_core_site_build_topics();
    $nonSiteTopics = array_values(array_diff($topics, $siteCore));
    if ($nonSiteTopics !== []) {
        return true;
    }

    if (!ai_chat_is_project_site_intent($message, $conversationHistory)) {
        return false;
    }

    if (ai_chat_message_implies_execute_intent($message)) {
        return true;
    }

    if (!ai_chat_session_has_site_build_progress($conversationHistory)) {
        return true;
    }

    return (bool) preg_match(
        '/\b(build|create|make|design|set up|setup|launch|start)\b/i',
        $message
    );
}

/**
 * Load full playbook markdown for the given topics (server-side — no read_birkly_docs tool needed).
 *
 * @param list<string> $topics
 */
function birkly_ai_build_auto_playbook_section(array $topics, int $maxCharsPerTopic = 25000): string
{
    if ($topics === []) {
        return '';
    }

    require_once __DIR__ . '/../api/ai_helpers.php';

    $lines = [
        'BIRKLY PLAYBOOKS (pre-loaded automatically — follow step order; do NOT call read_birkly_docs for these topics this turn):',
        '',
    ];

    foreach ($topics as $topic) {
        $doc = readBirklyDocsTopic($topic);
        if ($doc === null) {
            continue;
        }
        $text = (string) ($doc['text'] ?? '');
        if ($text === '') {
            continue;
        }
        if (strlen($text) > $maxCharsPerTopic) {
            $text = substr($text, 0, $maxCharsPerTopic) . "\n\n[truncated]";
        }
        $lines[] = '--- ' . ($doc['title'] ?? $topic) . ' (' . $topic . ') ---';
        $lines[] = $text;
        $lines[] = '';
    }

    if (count($lines) <= 2) {
        return '';
    }

    return implode("\n", $lines);
}

/**
 * MCP initialize instructions — direct-execution playbook + cheat sheet; full site playbooks on demand.
 */
function birkly_ai_mcp_initialize_instructions(): string
{
    $playbooks = birkly_ai_build_auto_playbook_section(birkly_ai_mcp_initialize_playbook_topics());
    $siteBuildCheat = birkly_ai_mcp_site_build_cheat_sheet();

    $header = "You are connected to a Birkly CMS instance via MCP.\n"
        . "Users may give very short prompts (e.g. \"build me a bakery website\") — aim to deliver a complete Birkly project site when that is what they want.\n\n";

    $directExecution = "DIRECT EXECUTION (inbound MCP — required for tenant/site work):\n"
        . "- Use MCP tools/call for all writes: create_entry, write_project_file, cms_admin_action, commerce_*, automation_*, etc.\n"
        . "- Do NOT write PHP/bash/curl harnesses, seed scripts, or edit content/collections/** on disk for CMS or site tasks.\n"
        . "- Repeating the same tool N times is correct; use cms_bulk_entry_action or entries.bulk only for real bulk.\n"
        . "- Built-in admin chat {\"actions\":[...]} batching is NOT MCP — one tool per tools/call.\n"
        . "- read_birkly_docs \"mcp-direct-execution\" for anti-patterns; \"mcp-capabilities\" for tool map.\n\n";

    $rules = "GUIDANCE (role permissions + MCP approval settings are authoritative — playbooks are tips, not extra restrictions):\n"
        . "- mcp-direct-execution and ai-quality-guide when unsure; playbooks-index for routing\n"
        . "- Infer content model from the user's request (what repeats, what's shared, forms, sub-collections)\n"
        . "- Site builds: read_birkly_docs web-project-patterns, site-building, fieldtypes, public-forms once if the cheat sheet is not enough\n"
        . "- Admin help topics link to playbooks via ai_topic (e.g. entries→content-model, mcp-connections→mcp-setup)\n"
        . "- List pages: loops need allow_public_read: true on the collection; detail pages: ?collection=<slug>&slug={slug} with NO collection loop on detail HTML\n"
        . "- Images on the site: use image/gallery/media fieldtypes + media library — not text/url fields for CMS assets\n"
        . "- Every templated HTML page MUST include <script src=\"/birkly-client.js\"></script>\n"
        . "- Define collection fields BEFORE create_entry — never leave fields: []; read fieldtypes for type names\n"
        . "- read_collection before writing form HTML — field slugs must match name=\"{slug}\" exactly\n"
        . "- Use {entry for} for contact forms — NEVER custom fetch JS with wrong payloads (see public-forms known bad patterns)\n"
        . "- Use get_project_info site_url_prefix for asset/page URLs in HTML (e.g. /project/css/…)\n"
        . "- create_entry auto-generates slug from title — use {slug} in list→detail links\n"
        . "- Tool write paths: index.html, css/style.css — never prefix project/ on write_project_file\n"
        . "- Plugins: list_plugins before assuming Commerce/Events/User Management exist — install via Hub; active plugins add commerce_* / automation_* MCP tools\n"
        . "- mcp-direct-execution playbook is pre-loaded below; other playbooks load via read_birkly_docs — not a permission layer\n"
        . "- After a Birkly upgrade, reconnect the MCP client or call tools/list again — some clients cache tool schemas from initialize\n\n";

    return trim($header . $directExecution . $siteBuildCheat . $rules . ($playbooks !== '' ? $playbooks . "\n" : ''));
}

/**
 * Server-side project discovery reads for site-build prompts.
 *
 * @return list<array<string,mixed>>
 */
function ai_chat_site_build_discovery_actions(): array
{
    return [
        ['type' => 'get_project_info', 'data' => [], 'description' => 'Get project site info'],
        ['type' => 'list_project_files', 'data' => ['path' => ''], 'description' => 'List project files'],
        ['type' => 'list_collections', 'data' => [], 'description' => 'List collections'],
    ];
}

/**
 * Whether to run server-side project discovery before the AI call.
 */
function birkly_ai_should_auto_project_discovery(string $message, array $conversationHistory = []): bool
{
    if (!ai_chat_is_project_site_intent($message, $conversationHistory)) {
        return false;
    }

    if (ai_chat_message_implies_analysis_intent($message, $conversationHistory)
        && !ai_chat_message_implies_write_intent($message, $conversationHistory)) {
        return false;
    }

    return ai_chat_message_implies_write_intent($message, $conversationHistory)
        || ai_chat_message_implies_execute_intent($message);
}

/**
 * Execute discovery reads and format for system prompt injection.
 *
 * @param array<string,mixed> $aiUser
 */
function birkly_ai_build_project_discovery_prompt_section(array $aiUser): string
{
    require_once __DIR__ . '/../api/ai_read_actions.php';

    $sections = [
        'PROJECT DISCOVERY (pre-loaded automatically — do NOT call get_project_info or list_project_files again this turn unless the user changed files):',
        '',
    ];

    foreach (ai_chat_site_build_discovery_actions() as $action) {
        try {
            $result = executeReadAction($action, $aiUser);
            $formatted = ai_chat_format_read_result_for_followup($result, [$action]);
            if ($formatted !== '') {
                $sections[] = trim($formatted);
            }
        } catch (Throwable $e) {
            error_log('Auto project discovery failed: ' . $e->getMessage());
        }
    }

    if (count($sections) <= 2) {
        return '';
    }

    return implode("\n\n", $sections) . "\n\n";
}

/**
 * Append auto-loaded playbooks and project discovery to a chat system prompt.
 *
 * @param array<string,mixed> $aiUser
 */
function birkly_ai_enrich_system_prompt_for_message(
    string $basePrompt,
    string $message,
    array $conversationHistory,
    array $aiUser
): string {
    $extra = '';

    if (birkly_ai_should_auto_inject_playbooks($message, $conversationHistory)) {
        $topics = birkly_ai_detect_playbook_topics($message, $conversationHistory);
        $playbookSection = birkly_ai_build_auto_playbook_section($topics);
        if ($playbookSection !== '') {
            $extra .= $playbookSection . "\n\n";
        }
    }

    if (birkly_ai_should_auto_project_discovery($message, $conversationHistory)) {
        $discoverySection = birkly_ai_build_project_discovery_prompt_section($aiUser);
        if ($discoverySection !== '') {
            $extra .= $discoverySection;
        }
    }

    if ($extra === '') {
        return $basePrompt;
    }

    return rtrim($basePrompt) . "\n\n" . rtrim($extra) . "\n";
}

/**
 * Short playbook index for every chat system prompt (L1).
 */
function birkly_ai_playbooks_prompt_section(): string
{
    $byCategory = [];
    foreach (birkly_ai_playbook_catalog() as $def) {
        $byCategory[$def['category']][] = $def;
    }

    $lines = [
        'PLAYBOOKS — relevant playbooks are auto-loaded server-side when intent matches (site build, forms, MCP, plugins, etc.).',
        'For topics not yet loaded, use `read_birkly_docs` with the topic slug below.',
        'Unsure? read_birkly_docs "ai-quality-guide" or "playbooks-index" once, then execute.',
        'Site/portfolio build: follow pre-loaded site-building + web-project-patterns — do not loop on get_project_info.',
        '',
        'Quality: schema before entries before HTML; read_collection before forms; birkly-client.js on every templated page.',
        '',
    ];

    foreach ($byCategory as $category => $items) {
        $lines[] = $category . ':';
        foreach ($items as $def) {
            $lines[] = '  - ' . $def['topic'] . ': ' . $def['title'];
        }
        $lines[] = '';
    }

    $lines[] = 'After a playbook is loaded: follow its step order. Do not repeat discovery reads you already have in this turn.';
    return implode("\n", $lines);
}

/**
 * Detect website / project-folder build intent from message + recent history.
 */
function ai_chat_is_planning_request(string $message): bool
{
    return (bool) preg_match(
        '/\b(outline|plan(?:ning)?|break\s*down|roadmap|step\s*by\s*step|layout|sketch|before you (?:start|execute)|clear path|plant this task|think through|map out)\b/i',
        $message
    );
}

function ai_chat_is_proceed_message(string $message): bool
{
    if (ai_chat_is_planning_request($message)) {
        return false;
    }

    // Explicit proceed phrases only — bare "yes"/"one"/"finish" match normal conversation.
    return (bool) preg_match(
        '/\b(proceed|continue|next step|go on|keep going|move on|start executing|run it|go ahead|until (?:everything|done|finished)|til everything)\b/i',
        $message
    );
}

function ai_chat_is_status_request(string $message): bool
{
    return (bool) preg_match(
        '/\b(what comes next|what(?:\'s| is) next|where are we|current status|progress update|what did you do|what have you done|what was done|show progress|status report)\b/i',
        $message
    );
}

/**
 * True when deterministic site-build automation has no remaining steps.
 *
 * @param array<string,mixed> $systemContext
 */
function ai_chat_site_build_is_automated_complete(array $conversationHistory, array $systemContext): bool
{
    if (!ai_chat_session_has_site_build_progress($conversationHistory)) {
        return false;
    }

    return str_contains(
        ai_chat_site_build_next_step_hint(ai_chat_site_build_state($conversationHistory, $systemContext)),
        'Automated site-build steps are complete'
    );
}

/**
 * Drop write actions that session notes already recorded as completed.
 *
 * @param list<array<string,mixed>> $actions
 * @return list<array<string,mixed>>
 */
function ai_chat_filter_already_completed_actions(array $actions, array $conversationHistory): array
{
    $done = ai_chat_parse_session_notes_from_history($conversationHistory);

    return array_values(array_filter($actions, static function (array $action) use ($done): bool {
        $type = (string) ($action['type'] ?? '');
        $data = is_array($action['data'] ?? null) ? $action['data'] : [];

        if (in_array($type, ['write_project_file', 'create_project_file'], true)) {
            $path = (string) ($data['path'] ?? '');
            return $path === '' || !in_array($path, $done['project_files'], true);
        }
        if ($type === 'create_entry') {
            $coll = (string) ($data['collection'] ?? '');
            return $coll === '' || !in_array($coll, $done['entries'], true);
        }
        if ($type === 'update_collection') {
            $slug = (string) ($data['slug'] ?? $data['collection'] ?? '');
            return $slug === '' || !in_array($slug, $done['collections'], true);
        }

        return true;
    }));
}

/**
 * True when recent conversation shows an explicit website / project-folder build.
 */
function ai_chat_conversation_has_site_build_intent(array $conversationHistory): bool
{
    $haystack = strtolower(implode("\n", array_column(array_slice($conversationHistory, -12), 'content')));
    return (bool) preg_match(
        '/\b(site-building|write_project|create_project|index\.html|project\/|portfolio|build\s+(?:a\s+)?(?:site|website|gallery)|site builder|landing page|gallery site)\b/i',
        $haystack
    );
}

function ai_chat_session_has_site_build_progress(array $conversationHistory): bool
{
    $done = ai_chat_parse_session_notes_from_history($conversationHistory);

    // Project file writes are a definitive site-build signal.
    if ($done['project_files'] !== []) {
        return true;
    }

    // CMS-only actions (entries/collections) count as site-build progress only in an
    // explicit site-build conversation — not after generic "create a blog post" work.
    if (($done['collections'] !== [] || $done['entries'] !== []) && ai_chat_conversation_has_site_build_intent($conversationHistory)) {
        return true;
    }

    return false;
}

function ai_chat_is_project_site_intent(string $message, array $conversationHistory = []): bool
{
    $haystack = strtolower($message);
    $recent = array_slice($conversationHistory, -6);
    foreach ($recent as $msg) {
        $haystack .= ' ' . strtolower((string) ($msg['content'] ?? ''));
    }
    return (bool) preg_match(
        '/\b(website|web site|webpage|web page|homepage|home page|portfolio|project\/|project folder|index\.html|write_project|create_project|'
        . 'build\s+(?:a\s+|me\s+(?:a\s+)?)?(?:site|website|web\s*project|page|pages)|'
        . 'site builder|gallery site|landing page|\bgallery\b|\bartist\b|artworks?\b|'
        . 'online presence|web presence|web project|'
        . 'bakery|restaurant|cafe|coffee shop|salon|barber|dentist|clinic|agency|studio|'
        . 'boutique|storefront|business site|company site|small business|my business|my shop|my store)\b/i',
        $haystack
    );
}

/**
 * True when the user wants analysis/review of existing data (not CMS writes).
 */
function ai_chat_message_implies_analysis_intent(string $message, array $conversationHistory = []): bool
{
    $current = strtolower(trim($message));
    if ($current === '') {
        return false;
    }

    if (preg_match('/\b(do it|do that)\b.*\btell me\b|\btell me\b.*\b(do it|do that)\b/i', $current)) {
        $hist = $current;
        foreach (array_slice($conversationHistory, -6) as $msg) {
            $hist .= ' ' . strtolower((string) ($msg['content'] ?? ''));
        }
        if (preg_match('/\b(review|analyze|analyse|optimize|optimise|audit)\b/i', $hist)) {
            return true;
        }
    }

    if (ai_chat_message_implies_execute_intent($message)) {
        return false;
    }

    if (preg_match(
        '/\b(review|analyze|analyse|audit|optimize|optimise|improve|what to (fix|change|optimize|improve|do)|tell me (what|about|how)|what do you think|recommend(?:ation)?s?|suggest(?:ion)?s?|feedback|critique|assessment|look over|check (the|my|this) (site|website|project|page)|what should i (fix|change|improve))\b/i',
        $current
    )) {
        return true;
    }

    if (preg_match('/\b(so\?|what is the result|what(?:\'s| is) the (result|verdict|assessment)|tell me the result)\b/i', $current)) {
        $haystack = $current;
        foreach (array_slice($conversationHistory, -6) as $msg) {
            $haystack .= ' ' . strtolower((string) ($msg['content'] ?? ''));
        }
        return (bool) preg_match(
            '/\b(review|analyze|analyse|optimize|optimise|audit)\b/i',
            $haystack
        );
    }

    return false;
}

/**
 * True when the user confirms execution of a previously discussed plan.
 */
function ai_chat_message_implies_execute_intent(string $message): bool
{
    $current = strtolower(trim($message));
    if ($current === '') {
        return false;
    }

    return (bool) preg_match(
        '/\b(yes[, ]*(please|go ahead)?|execute|implement( all| these| them)?|apply( all| these| them)?|do (it|them|all|step|that)|go ahead|proceed|continue|start (now|executing|step|with)|run (it|them|all)|make (it|them) happen|one go|in sequence|all of them|tackle( it| them| step| that| this| now)?|work on step|do step|start step|step \d+)\b/i',
        $current
    );
}

/**
 * True when assistant text is a placeholder before reads, not a real answer.
 */
function ai_chat_response_is_read_stub(string $message): bool
{
    $message = trim($message);
    if ($message === '') {
        return true;
    }
    if (preg_match('/^(let me read|i[\'\x{2019}]ll read|i will read|reading (the|your)|give you a thorough)\b/iu', $message)) {
        return true;
    }
    return strlen($message) < 100
        && (bool) preg_match('/\b(read|retrieve|fetch|look at) (the|your|project|site|actual|files)\b/i', $message);
}

/**
 * True when the user message asks the assistant to change CMS/project state (not just read/review).
 */
function ai_chat_message_implies_write_intent(string $message, array $conversationHistory = []): bool
{
    $haystack = strtolower(trim($message));
    if ($haystack === '') {
        return false;
    }

    if (ai_chat_message_implies_analysis_intent($message, $conversationHistory)) {
        return false;
    }

    if (preg_match('/\b(do it|do that)\b.*\btell me\b|\btell me\b.*\b(do it|do that)\b/i', $haystack)) {
        return false;
    }

    if (ai_chat_message_implies_execute_intent($message)) {
        return true;
    }

    $readOnlyQuestion = preg_match(
        '/^(what|how|show|list|tell me|describe|explain|review|check|look at|read|who|when|where|why|can you see|does it)\b/i',
        $haystack
    ) && !preg_match(
        '/\b(fix|update|change|write|create|add|remove|delete|deploy|commit|style|design|dark|theme|try again|proceed)\b/i',
        $haystack
    );
    if ($readOnlyQuestion) {
        return false;
    }

    if (preg_match(
        '/\b(fix(ed|ing)?|update(d|s|ing)?|write|written|create(d|s|ing)?|change(d|s|ing)?|modify|deploy(ed|ing)?|commit(ted|ing)?|implement|apply|restyle|redesign|try again|please proceed|go ahead|do it now|make it|rebuild|add\s+(css|html|styles?|dark|theme))\b/i',
        $haystack
    )) {
        return true;
    }

    // Casual site-build prompts: "build me a bakery website", "website for my restaurant"
    if (preg_match(
        '/\b(build|create|make|design|set up|setup|launch|need)\b.{0,40}\b(website|web site|site|webpage|web page|web project|online presence)\b/i',
        $haystack
    ) || preg_match(
        '/\b(website|web site|site|webpage|web page)\b.{0,40}\b(for|for my|for our)\b/i',
        $haystack
    )) {
        return true;
    }

    if (preg_match('/\b(yes|proceed|continue|ok|okay|sure)\b/i', $haystack)
        && ai_chat_is_project_site_intent($message, $conversationHistory)) {
        return true;
    }

    return ai_chat_is_project_site_intent($message, $conversationHistory)
        && preg_match('/\b(build|create|make|design|style|dark|theme|portfolio|gallery|landing)\b/i', $haystack);
}

/**
 * Default project reads for review/analysis when the model forgets to call tools.
 *
 * @return list<array<string,mixed>>
 */
function ai_chat_default_project_read_actions(): array
{
    return [
        ['type' => 'get_project_info', 'data' => [], 'description' => 'Get project site info'],
        ['type' => 'list_project_files', 'data' => ['path' => ''], 'description' => 'List project files'],
        ['type' => 'read_project_file', 'data' => ['path' => 'index.html'], 'description' => 'Read index.html'],
        ['type' => 'read_project_file', 'data' => ['path' => 'css/style.css'], 'description' => 'Read css/style.css'],
    ];
}

/**
 * True when assistant prose claims work was done without a matching executed action.
 */
function ai_chat_response_implies_false_execution_claim(string $message): bool
{
    return (bool) preg_match(
        '/\b(I have (now )?(written|updated|deployed|fixed|deleted|committed)|have been (written|updated|deployed|fixed)|files have been|actions (were )?executed|cleanup is complete)\b/i',
        $message
    );
}

/**
 * True when read results already include project site discovery data.
 *
 * @param list<array<string,mixed>> $readData
 */
function ai_chat_read_data_has_project_context(array $readData): bool
{
    $hasInfo = false;
    $hasFiles = false;
    foreach ($readData as $result) {
        if (!($result['success'] ?? false)) {
            continue;
        }
        $data = $result['data'] ?? [];
        if (isset($data['site_dir']) || isset($data['templating'])) {
            $hasInfo = true;
        }
        if (isset($data['path']) && (isset($data['files']) || isset($data['entries'])) && !isset($data['collection'])) {
            $hasFiles = true;
        }
    }
    return $hasInfo && $hasFiles;
}

/**
 * Format one read-action result for follow-up AI context.
 *
 * @param array<string,mixed> $readResult
 * @param list<array<string,mixed>> $readActions
 */
function ai_chat_format_read_result_for_followup(array $readResult, array $readActions): string
{
    if (!($readResult['success'] ?? false)) {
        return '';
    }
    $data = $readResult['data'] ?? [];
    if (!is_array($data)) {
        return '';
    }

    if (isset($data['file']) && is_array($data['file'])) {
        $path = $data['file']['path'] ?? $data['file']['relative_path'] ?? 'unknown';
        $content = $data['file']['content'] ?? '';
        if (is_string($content) && strlen($content) > 12000) {
            $content = substr($content, 0, 12000) . "\n\n[truncated]";
        }
        return "PROJECT FILE ({$path}):\n" . json_encode($data['file'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    if (isset($data['site_dir']) || isset($data['templating'])) {
        return "PROJECT SITE INFO (from get_project_info — do NOT call get_project_info again this turn):\n"
            . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    if (isset($data['path']) && isset($data['count']) && !isset($data['collection'])) {
        $files = $data['files'] ?? $data['entries'] ?? [];
        return "PROJECT FILES at path '{$data['path']}' (count: {$data['count']}):\n"
            . json_encode($files, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    if (isset($data['entry'])) {
        $entry = $data['entry'];
        $collectionSlug = '';
        foreach ($readActions as $readAction) {
            if (isset($readAction['data']['collection'])) {
                $collectionSlug = (string) $readAction['data']['collection'];
                break;
            }
        }
        $out = "ENTRY DATA:\n- Collection: {$collectionSlug}\n";
        $out .= "- Title: " . ($entry['title'] ?? 'N/A') . "\n";
        $out .= "- Slug: " . ($entry['slug'] ?? 'N/A') . "\n";
        $out .= "\nFULL ENTRY (JSON):\n" . json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
        return $out;
    }

    if (isset($data['entries']) && is_array($data['entries'])) {
        $collectionSlug = '';
        foreach ($readActions as $readAction) {
            if (($readAction['type'] ?? '') === 'list_entries' && isset($readAction['data']['collection'])) {
                $collectionSlug = (string) $readAction['data']['collection'];
                break;
            }
        }
        $entries = $data['entries'];
        $out = "FOUND " . count($entries) . " ENTRIES in collection '{$collectionSlug}':\n";
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $out .= '- ' . ($entry['title'] ?? 'Untitled') . ' (slug: ' . ($entry['slug'] ?? 'N/A') . ")\n";
        }
        $out .= "\nFULL ENTRIES (JSON):\n" . json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
        return $out;
    }

    if (isset($data['collections']) && is_array($data['collections'])) {
        $collections = $data['collections'];
        $out = 'FOUND ' . count($collections) . " COLLECTIONS:\n";
        foreach ($collections as $collection) {
            if (!is_array($collection)) {
                continue;
            }
            $out .= '- ' . ($collection['name'] ?? 'Untitled') . ' (slug: ' . ($collection['slug'] ?? 'N/A') . ")\n";
        }
        $out .= "\nFULL COLLECTIONS (JSON):\n" . json_encode($collections, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
        return $out;
    }

    if (isset($data['pages'])) {
        return "PAGES:\n" . json_encode($data['pages'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    if (isset($data['media'])) {
        return "MEDIA:\n" . json_encode($data['media'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    if (isset($data['users'])) {
        return "USERS:\n" . json_encode($data['users'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    if (isset($data['slug'], $data['title']) && isset($data['text'])) {
        return "BIRKLY DOCS TOPIC:\n" . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
    }

    return "READ RESULT:\n" . json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";
}

/**
 * Dedupe write actions by type + target path/slug.
 *
 * @param list<array<string,mixed>> $actions
 * @return list<array<string,mixed>>
 */
function ai_chat_dedupe_write_actions(array $actions): array
{
    $seen = [];
    $out = [];
    foreach ($actions as $action) {
        $type = (string) ($action['type'] ?? '');
        $data = is_array($action['data'] ?? null) ? $action['data'] : [];
        $key = $type;
        if ($type === 'write_project_file' || $type === 'create_project_file' || $type === 'delete_project_file') {
            $key .= ':' . ($data['path'] ?? '');
        } elseif ($type === 'update_collection' || $type === 'delete_collection' || $type === 'read_collection') {
            $key .= ':' . ($data['slug'] ?? $data['collection'] ?? '');
        } elseif ($type === 'create_page' || $type === 'update_page' || $type === 'delete_page') {
            $key .= ':' . ($data['slug'] ?? '');
        } elseif ($type === 'create_entry' || $type === 'update_entry') {
            $key .= ':' . ($data['collection'] ?? '') . ':' . ($data['slug'] ?? $data['title'] ?? '');
        }
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $action;
    }
    return $out;
}

/**
 * Compact session notes appended to persisted assistant messages.
 *
 * @param list<array<string,mixed>> $executionResults
 */
function ai_chat_build_session_notes(array $executionResults): string
{
    $written = [];
    $updated = [];
    $failed = [];
    foreach ($executionResults as $result) {
        if (!($result['success'] ?? false)) {
            $failed[] = ($result['action_type'] ?? 'action') . ': ' . ($result['message'] ?? 'failed');
            continue;
        }
        $type = (string) ($result['action_type'] ?? '');
        $data = is_array($result['action_data'] ?? null) ? $result['action_data'] : [];
        if (in_array($type, ['write_project_file', 'create_project_file'], true) && !empty($data['path'])) {
            $written[] = (string) $data['path'];
        } elseif ($type === 'update_collection' && !empty($data['slug'])) {
            $updated[] = 'collection:' . $data['slug'];
        } elseif ($type === 'create_entry' && !empty($data['collection'])) {
            $updated[] = 'entry:' . $data['collection'];
        }
    }
    if ($written === [] && $updated === [] && $failed === []) {
        return '';
    }
    $parts = [];
    if ($written !== []) {
        $parts[] = 'project files: ' . implode(', ', array_unique($written));
    }
    if ($updated !== []) {
        $parts[] = 'cms: ' . implode(', ', array_unique($updated));
    }
    if ($failed !== []) {
        $parts[] = 'failed: ' . implode('; ', array_slice($failed, 0, 3));
    }
    return "\n\n[Session notes — already done this conversation, do not repeat: " . implode(' | ', $parts) . ']';
}

/**
 * Parse session notes embedded in persisted assistant messages.
 *
 * @return array{collections: list<string>, entries: list<string>, project_files: list<string>}
 */
function ai_chat_parse_session_notes_from_history(array $conversationHistory): array
{
    $parsed = ['collections' => [], 'entries' => [], 'project_files' => []];
    foreach ($conversationHistory as $msg) {
        $content = (string) ($msg['content'] ?? '');
        if (!str_contains($content, '[Session notes')) {
            continue;
        }
        if (preg_match('/project files:\s*([^|\]]+)/', $content, $m)) {
            foreach (explode(',', $m[1]) as $path) {
                $path = trim($path);
                if ($path !== '') {
                    $parsed['project_files'][] = $path;
                }
            }
        }
        if (preg_match('/cms:\s*([^|\]]+)/', $content, $m)) {
            foreach (explode(',', $m[1]) as $item) {
                $item = trim($item);
                if (str_starts_with($item, 'collection:')) {
                    $parsed['collections'][] = substr($item, strlen('collection:'));
                } elseif (str_starts_with($item, 'entry:')) {
                    $parsed['entries'][] = substr($item, strlen('entry:'));
                }
            }
        }
    }
    $parsed['collections'] = array_values(array_unique($parsed['collections']));
    $parsed['entries'] = array_values(array_unique($parsed['entries']));
    $parsed['project_files'] = array_values(array_unique($parsed['project_files']));
    return $parsed;
}

/**
 * @param array<string,mixed> $systemContext
 * @return array{collections: list<string>, entries: list<string>, project_files: list<string>, site_slugs: list<string>}
 */
function ai_chat_site_build_state(array $conversationHistory, array $systemContext): array
{
    $done = ai_chat_parse_session_notes_from_history($conversationHistory);
    $collectionMap = [];
    foreach ($systemContext['collections'] ?? [] as $coll) {
        if (!is_array($coll)) {
            continue;
        }
        $slug = (string) ($coll['slug'] ?? '');
        if ($slug !== '') {
            $collectionMap[$slug] = $coll;
        }
    }

    $siteSlugs = array_values(array_filter(
        ['about', 'artworks', 'contact', 'gallery', 'projects', 'portfolio'],
        static fn (string $s): bool => isset($collectionMap[$s])
    ));
    if ($siteSlugs === []) {
        $siteSlugs = array_slice(array_keys($collectionMap), 0, 4);
    }

    return [
        'collections' => $done['collections'],
        'entries' => $done['entries'],
        'project_files' => $done['project_files'],
        'site_slugs' => $siteSlugs,
        'collection_map' => $collectionMap,
    ];
}

/**
 * @param array<string,mixed> $action
 */
function ai_chat_describe_planned_action(array $action): string
{
    $description = trim((string) ($action['description'] ?? ''));
    if ($description !== '') {
        return $description;
    }

    $type = (string) ($action['type'] ?? 'action');
    $data = is_array($action['data'] ?? null) ? $action['data'] : [];

    switch ($type) {
        case 'create_entry':
            $coll = (string) ($data['collection'] ?? '');
            $title = (string) ($data['title'] ?? '');
            return 'Create published entry in **' . $coll . '**' . ($title !== '' ? ' ("' . $title . '")' : '');
        case 'write_project_file':
        case 'create_project_file':
            return 'Write **project/' . (string) ($data['path'] ?? '?') . '**';
        case 'update_collection':
            return 'Update collection **' . (string) ($data['slug'] ?? $data['collection'] ?? '?') . '**';
        case 'create_page':
            return 'Create page **' . (string) ($data['title'] ?? $data['slug'] ?? '?') . '**';
        default:
            return $type;
    }
}

/**
 * Live status label while an action runs (chat progress UI).
 *
 * @param array<string,mixed> $action
 */
function ai_chat_status_label_for_action(array $action): string
{
    $label = ai_chat_describe_planned_action($action);
    return str_ends_with($label, '…') ? $label : $label . '…';
}

/**
 * @param array<string,mixed> $result
 */
function ai_chat_describe_executed_action(array $result): string
{
    $ok = !empty($result['success']);
    $mark = $ok ? '✓' : '✗';
    $type = (string) ($result['action_type'] ?? 'action');
    $data = is_array($result['action_data'] ?? null) ? $result['action_data'] : [];
    $resultData = is_array($result['data'] ?? null) ? $result['data'] : [];
    $detail = '';

    switch ($type) {
        case 'create_entry':
            $coll = (string) ($data['collection'] ?? '');
            $title = (string) ($data['title'] ?? ($resultData['entry']['title'] ?? ''));
            $entryId = (string) ($resultData['entry_id'] ?? ($resultData['entry']['id'] ?? ''));
            $detail = 'entry in **' . $coll . '**';
            if ($title !== '') {
                $detail .= ' — "' . $title . '"';
            }
            if ($entryId !== '') {
                $detail .= ' (id: ' . $entryId . ')';
            }
            break;
        case 'write_project_file':
        case 'create_project_file':
            $path = (string) ($data['path'] ?? ($resultData['path'] ?? ''));
            $detail = '**project/' . $path . '**';
            break;
        case 'update_collection':
            $detail = 'collection **' . (string) ($data['slug'] ?? $data['collection'] ?? '') . '**';
            break;
        case 'create_page':
            $detail = 'page **' . (string) ($data['title'] ?? $data['slug'] ?? '') . '**';
            break;
        default:
            $detail = trim((string) ($data['path'] ?? $data['slug'] ?? $data['collection'] ?? ''));
            if ($detail === '') {
                $detail = $type;
            }
    }

    $line = $mark . ' **' . $type . '** — ' . $detail;
    if (!$ok) {
        $err = trim((string) ($result['message'] ?? 'failed'));
        if ($err !== '') {
            $line .= ' — _' . $err . '_';
        }
    }

    return $line;
}

/**
 * @param array{collections: list<string>, entries: list<string>, project_files: list<string>, site_slugs: list<string>, collection_map: array<string,mixed>} $state
 */
function ai_chat_site_build_next_step_hint(array $state): string
{
    $siteSlugs = $state['site_slugs'];
    $doneEntries = $state['entries'];
    $doneFiles = $state['project_files'];
    $collectionMap = $state['collection_map'];

    foreach ($siteSlugs as $slug) {
        if (!in_array($slug, $doneEntries, true)) {
            return 'Say **proceed** to seed the next collection entries (' . $slug . ' and others pending).';
        }
    }

    $hasIndex = in_array('index.html', $doneFiles, true);
    if (!$hasIndex) {
        return 'Say **proceed** to create **project/index.html** and **project/css/style.css**.';
    }

    $pendingPages = [];
    if (isset($collectionMap['about']) && !in_array('about.html', $doneFiles, true)) {
        $pendingPages[] = 'about.html';
    }
    if (isset($collectionMap['contact']) && !in_array('contact.html', $doneFiles, true)) {
        $pendingPages[] = 'contact.html';
    }
    if ($pendingPages !== []) {
        return 'Say **proceed** to create **project/' . implode('** and **project/', $pendingPages) . '**.';
    }

    return 'Automated site-build steps are complete. Open **project/** to review, or describe refinements (design, copy, extra pages).';
}

/**
 * @param array{collections: list<string>, entries: list<string>, project_files: list<string>, site_slugs: list<string>, collection_map: array<string,mixed>} $state
 */
function ai_chat_format_site_build_plan_status(array $state): string
{
    $lines = ['### Plan status'];

    $entryParts = [];
    foreach ($state['site_slugs'] as $slug) {
        $entryParts[] = $slug . (in_array($slug, $state['entries'], true) ? ' ✓' : ' ○');
    }
    if ($entryParts !== []) {
        $lines[] = '**Phase 1 — Seed entries:** ' . implode(', ', $entryParts);
    }

    $fileTargets = ['index.html', 'css/style.css', 'about.html', 'contact.html'];
    $fileParts = [];
    foreach ($fileTargets as $path) {
        if ($path === 'about.html' && !isset($state['collection_map']['about'])) {
            continue;
        }
        if ($path === 'contact.html' && !isset($state['collection_map']['contact'])) {
            continue;
        }
        $fileParts[] = $path . (in_array($path, $state['project_files'], true) ? ' ✓' : ' ○');
    }
    if ($fileParts !== []) {
        $lines[] = '**Phase 2 — Project files:** ' . implode(', ', $fileParts);
    }

    $automatedComplete = str_contains(ai_chat_site_build_next_step_hint($state), 'Automated site-build steps are complete');
    $lines[] = '**Phase 3 — Review & refine:** ' . ($automatedComplete ? 'ready' : 'in progress');

    return implode("\n", $lines);
}

/**
 * @param array{collections: list<string>, entries: list<string>, project_files: list<string>, site_slugs: list<string>, collection_map: array<string,mixed>} $state
 * @param list<array<string,mixed>> $executedActions
 * @return array{collections: list<string>, entries: list<string>, project_files: list<string>, site_slugs: list<string>, collection_map: array<string,mixed>}
 */
function ai_chat_state_after_execution(array $state, array $executedActions): array
{
    foreach ($executedActions as $result) {
        if (empty($result['success'])) {
            continue;
        }
        $type = (string) ($result['action_type'] ?? '');
        $data = is_array($result['action_data'] ?? null) ? $result['action_data'] : [];
        if ($type === 'create_entry' && !empty($data['collection'])) {
            $state['entries'][] = (string) $data['collection'];
        }
        if (in_array($type, ['write_project_file', 'create_project_file'], true) && !empty($data['path'])) {
            $state['project_files'][] = (string) $data['path'];
        }
        if ($type === 'update_collection' && !empty($data['slug'])) {
            $state['collections'][] = (string) $data['slug'];
        }
    }
    $state['entries'] = array_values(array_unique($state['entries']));
    $state['project_files'] = array_values(array_unique($state['project_files']));
    $state['collections'] = array_values(array_unique($state['collections']));
    return $state;
}

/**
 * @param list<array<string,mixed>> $executedActions
 * @param list<array<string,mixed>> $plannedActions
 * @param array<string,mixed> $systemContext
 */
function ai_chat_format_execution_report(
    array $executedActions,
    array $plannedActions,
    array $conversationHistory,
    array $systemContext
): string {
    if ($executedActions === [] && $plannedActions === []) {
        return '';
    }

    $sections = [];
    if ($executedActions !== []) {
        $lines = ['### Completed this step'];
        foreach ($executedActions as $index => $result) {
            $lines[] = ($index + 1) . '. ' . ai_chat_describe_executed_action($result);
        }
        $sections[] = implode("\n", $lines);
    } elseif ($plannedActions !== []) {
        $lines = ['### Planned this step'];
        foreach ($plannedActions as $index => $action) {
            $lines[] = ($index + 1) . '. ' . ai_chat_describe_planned_action($action);
        }
        $sections[] = implode("\n", $lines);
    }

    $state = ai_chat_site_build_state($conversationHistory, $systemContext);
    if ($executedActions !== []) {
        $state = ai_chat_state_after_execution($state, $executedActions);
    }
    if ($state['site_slugs'] !== [] && ai_chat_session_has_site_build_progress($conversationHistory)) {
        $sections[] = ai_chat_format_site_build_plan_status($state);
        $sections[] = '### What\'s next' . "\n" . ai_chat_site_build_next_step_hint($state);
    }

    return implode("\n\n", $sections);
}

/**
 * Human-readable site-build progress for proceed messages with no remaining automated steps.
 *
 * @param array<string,mixed> $systemContext
 */
function ai_chat_site_build_progress_summary(array $conversationHistory, array $systemContext): string
{
    $state = ai_chat_site_build_state($conversationHistory, $systemContext);
    if ($state['site_slugs'] === []) {
        return '';
    }

    return ai_chat_format_site_build_plan_status($state)
        . "\n\n### What's next\n"
        . ai_chat_site_build_next_step_hint($state);
}

/**
 * Build create_entry payload using collection schema field names when available.
 *
 * @param array<string,mixed> $coll
 * @return array<string,mixed>
 */
function ai_chat_build_entry_payload_for_collection(array $coll, string $slug): array
{
    $name = (string) ($coll['name'] ?? ucfirst($slug));
    $payload = [
        'collection' => $slug,
        'title' => $name . ' — welcome',
        'status' => 'published',
    ];
    $bodyField = 'text';
    foreach ($coll['fields'] ?? [] as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = (string) ($field['name'] ?? '');
        $fieldType = (string) ($field['type'] ?? 'text');
        if ($fieldName === '' || in_array($fieldName, ['title', 'slug'], true)) {
            continue;
        }
        if (in_array($fieldType, ['textarea', 'markdown', 'richtext', 'text', 'wysiwyg'], true)) {
            $bodyField = $fieldName;
            break;
        }
    }
    $payload[$bodyField] = 'Sample content for ' . $name . '. Edit in admin.';
    return $payload;
}

/**
 * Deterministic next actions when model returns prose on site-build "proceed".
 *
 * @param array<string,mixed> $systemContext
 * @return list<array<string,mixed>>
 */
function ai_chat_site_proceed_fallback_actions(array $conversationHistory, array $systemContext): array
{
    $done = ai_chat_parse_session_notes_from_history($conversationHistory);
    $collectionMap = [];
    foreach ($systemContext['collections'] ?? [] as $coll) {
        if (!is_array($coll)) {
            continue;
        }
        $slug = (string) ($coll['slug'] ?? '');
        if ($slug !== '') {
            $collectionMap[$slug] = $coll;
        }
    }
    if ($collectionMap === []) {
        return [];
    }

    $haystack = strtolower(implode("\n", array_column(array_slice($conversationHistory, -10), 'content')));
    $siteSlugs = array_values(array_filter(
        ['about', 'artworks', 'contact', 'gallery', 'projects', 'portfolio'],
        static fn (string $s): bool => isset($collectionMap[$s])
    ));
    if ($siteSlugs === []) {
        $siteSlugs = array_slice(array_keys($collectionMap), 0, 4);
    }

    $hasProjectIndex = in_array('index.html', $done['project_files'], true)
        || in_array('project/index.html', $done['project_files'], true);

    $allSiteEntriesDone = true;
    foreach ($siteSlugs as $slug) {
        if (!in_array($slug, $done['entries'], true)) {
            $allSiteEntriesDone = false;
            break;
        }
    }

    // Phase 1: seed entries for site collections not yet touched
    $entryActions = [];
    foreach ($siteSlugs as $slug) {
        if (in_array($slug, $done['entries'], true)) {
            continue;
        }
        $entryActions[] = [
            'type' => 'create_entry',
            'data' => ai_chat_build_entry_payload_for_collection($collectionMap[$slug], $slug),
            'description' => 'Seed published entry in ' . $slug,
        ];
        if (count($entryActions) >= 3) {
            break;
        }
    }
    if ($entryActions !== []) {
        return $entryActions;
    }

    // Phase 2: project shell (collections configured and entries seeded)
    if (!$hasProjectIndex && ($allSiteEntriesDone || $entryActions === [])) {
        $artSlug = isset($collectionMap['artworks']) ? 'artworks' : ($siteSlugs[0] ?? 'projects');
        $indexHtml = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Gallery</title>
  <link rel="stylesheet" href="css/style.css">
  <script src="/birkly-client.js"></script>
</head>
<body>
  <header><h1>Gallery</h1></header>
  <main>
    {for each entry in '{$artSlug}'}
      <article>
        <h2>{title}</h2>
        <div>{'description'}</div>
      </article>
    {endfor}
  </main>
</body>
</html>
HTML;
        return [
            [
                'type' => 'write_project_file',
                'data' => ['path' => 'index.html', 'content' => $indexHtml],
                'description' => 'Create gallery index.html in project/',
            ],
            [
                'type' => 'write_project_file',
                'data' => [
                    'path' => 'css/style.css',
                    'content' => "body { font-family: system-ui, sans-serif; margin: 0; padding: 2rem; }\nmain { display: grid; gap: 1.5rem; max-width: 960px; margin: 0 auto; }\narticle { padding: 1rem; border: 1px solid #e5e7eb; border-radius: 8px; }\n",
                ],
                'description' => 'Create gallery stylesheet in project/css/',
            ],
        ];
    }

    // Phase 3: about/contact pages when index exists
    if ($hasProjectIndex) {
        $pageActions = [];
        $pageDefs = [
            'about' => [
                'path' => 'about.html',
                'title' => 'About',
                'collection' => 'about',
            ],
            'contact' => [
                'path' => 'contact.html',
                'title' => 'Contact',
                'collection' => 'contact',
            ],
        ];
        foreach ($pageDefs as $def) {
            $path = $def['path'];
            if (in_array($path, $done['project_files'], true)) {
                continue;
            }
            if (!isset($collectionMap[$def['collection']])) {
                continue;
            }
            $collSlug = $def['collection'];
            $pageTitle = $def['title'];
            $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{$pageTitle}</title>
  <link rel="stylesheet" href="css/style.css">
  <script src="/birkly-client.js"></script>
</head>
<body>
  <header><a href="index.html">Gallery</a> · <h1>{$pageTitle}</h1></header>
  <main>
    {for each entry in '{$collSlug}'}
      <article>
        <h2>{title}</h2>
        <div>{'description'}</div>
      </article>
    {endfor}
  </main>
</body>
</html>
HTML;
            $pageActions[] = [
                'type' => 'write_project_file',
                'data' => ['path' => $path, 'content' => $html],
                'description' => 'Create ' . $path . ' in project/',
            ];
        }
        if ($pageActions !== []) {
            return $pageActions;
        }
    }

    return [];
}
