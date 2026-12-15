#!/usr/bin/env bash
# Lightweight public CI check for Birkly (template engine + syntax).
# Full admin suite lives in the private marketplace workspace.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"

echo "==> PHP syntax (core entrypoints)"
for f in server-router.php index.php admin/index.php core/version.php core/project_ssr.php scripts/validate-project-templates.php; do
  php -l "$f" >/dev/null
done

echo "==> Client inlines shared engine verbatim (P51-M5 drift guard)"
bash scripts/sync-template-engine-inline.sh --check
node --check birkly-client.js

echo "==> Shared template engine syntax suite (V-ENG-01..10)"
node tests/template-engine/run.js

echo "==> Client/server render parity suite (V-DEC-01..08)"
node tests/template-engine/parity_client_server_test.js

echo "==> Project SSR pipeline tests (V-SSR-01..10)"
php tests/project_ssr_test.php

echo "==> Project render settings API tests (V-SET-03/04/05/07)"
php tests/project_ssr_settings_api_test.php

echo "==> Custom 404 routing tests"
php tests/hosting_custom_404_test.php

echo "==> Hosting URL resolver tests"
php tests/hosting_urls_test.php

echo "==> Template region tests"
node tests/template_regions_test.js
node tests/birkly_region_test.js

echo "==> Client loading helpers tests (V-CLI-01..06)"
node tests/birkly_loading_test.js

echo "==> Phantom template validator self-test"
php scripts/validate-project-templates.php --self-test

echo "==> AI Presence tests"
php tests/ai_presence_storage_test.php
php tests/ai_presence_test.php

echo "==> DynamicItems multilang tests"
php tests/dynamicitems_multilang_test.php
php tests/dynamicitems_template_engine_test.php

echo "==> Multilanguage entry save tests"
php tests/multilang_entry_save_test.php
php tests/multilang_field_mode_test.php

echo "==> Admin entry save parity (golden)"
php tests/entry_save_parity_test.php
php tests/entry_save_core_test.php
php tests/entry_save_layering_test.php
php tests/sub_entry_dotted_id_test.php
php tests/sub_entry_save_core_test.php

echo "==> Sub-entry save parity (golden)"
php tests/sub_entry_save_parity_test.php
php tests/public_submit_save_parity_test.php
php tests/ai_approval_save_parity_test.php
php tests/entry_save_origin_strip_test.php
php tests/entry_save_origin_matrix_test.php
php tests/automation_entry_save_contract_test.php

echo "==> MCP update_collection multilanguage tests"
php tests/ai_update_collection_multilang_test.php

echo "==> MCP multilanguage end-to-end tests"
php tests/ai_multilang_mcp_e2e_test.php

echo "==> MCP update_entry multilang tests"
php tests/ai_update_entry_multilang_test.php

echo "==> MCP update_entry normalization tests"
php tests/ai_update_entry_normalization_test.php

echo "==> Help snapshot normalization tests"
php tests/help_docs_snapshot_test.php

echo "==> Other node template engine smoke tests"
node tests/for_loop_header_test.js
node tests/from_block_prefetch_test.js
node tests/loop_else_conditional_test.js
node tests/bundle_payload_validation_test.js
node tests/template_sanitize_test.js
# Note: marsk_render_engine_test.js needs marketplace starter fixtures; not required for public CI.

echo "==> Admin UI language picker"
php tests/admin_ui_languages_test.php

echo "==> Admin locale audit"
php scripts/i18n-audit.php --selectable --strict-quality

echo "==> First-hour UX regression tests"
php tests/collection_schema_reserved_test.php
php tests/entry_multilang_status_persist_test.php
php tests/plugin_user_management_activate_test.php
php tests/marsk_starter_schema_test.php
php tests/marsk_starter_blog_list_ssr_test.php
php tests/entry_scheduled_status_persist_test.php
php tests/entry_legacy_status_repair_test.php
php tests/hosting_project_redirect_query_test.php
php tests/admin_entry_editor_permalink_test.php
php tests/entry_legacy_status_public_read_test.php

echo "==> Admin API session guard"
php tests/admin_templates_security_test.php
php tests/api_endpoint_auth_guard_test.php
php tests/secret_key_rotation_test.php
php tests/onboarding_mutation_guard_test.php
php tests/onboarding_progress_sanitize_test.php

echo "==> Plugin role permissions (C3-1)"
php tests/plugin_role_permissions_test.php
php tests/plugin_role_permissions_legacy_test.php

echo "==> Rights cap hooks (C3-3)"
php tests/rights_cap_hooks_test.php

echo "==> Built-in server private path base detection"
php tests/birkly_paths_builtin_base_test.php
php tests/private_tree_http_test.php
php tests/plugins_lifecycle_permission_test.php

echo "==> Upgrade / Apache / auth regression"
php tests/htaccess_http_routes_test.php
php tests/admin_login_redirect_test.php
php tests/cms_release_runtime_paths_installed_test.php
php tests/cms_release_shipped_scripts_test.php
php tests/page_bundle_build_revision_cache_test.php
php tests/version_update_undo_test.php
php tests/hub_update_filesystem_test.php

echo "ci-check: PASS"
