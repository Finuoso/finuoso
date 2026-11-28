<?php

/*
 * laravel/mcp's own settings, of which Finuoso uses one: where a self-registering
 * client may send the browser back to. The package's default is `*` — any https
 * URL — and a registration is anonymous, so that would let anyone mint a client
 * that names itself "Claude" and redirects somewhere else. The consent screen
 * names the client, but a name is all it has to go on.
 *
 * Defaults to the hosted assistants' own origins plus loopback (a coding agent on
 * the user's own machine). A self-hoster adds an assistant with a comma-separated
 * FINUOSO_MCP_REDIRECT_DOMAINS. Keys not listed here keep the package's defaults.
 */
return [
    'redirect_domains' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'FINUOSO_MCP_REDIRECT_DOMAINS',
        'https://claude.ai,https://claude.com,https://chatgpt.com,http://localhost,http://127.0.0.1',
    ))))),

    // Private-use schemes a desktop client may register (`cursor://`, `vscode://`).
    'custom_schemes' => [],
];
