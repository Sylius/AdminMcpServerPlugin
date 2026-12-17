# Troubleshooting

## "Invalid key supplied" on OAuth endpoints

The JWT private/public keys are missing. Run:

```bash
php bin/console lexik:jwt:generate-keypair
```

## "Could not find the entrypoints file from Webpack"

Frontend assets are not built. Run:

```bash
yarn install
yarn build
php bin/console assets:install
```

Requires Node.js 20+. If using nvm: `nvm use 20`.

## "Cannot create union with both object and class type" during cache warmup

Raised by `gedmo/doctrine-extensions` below `3.22.2`, whose
`@phpstan-template T of Loggable|object` annotation `symfony/type-info` cannot
resolve while API Platform loads its routes (upstream: api-platform/core#8312).
The plugin conflicts with those versions, so `composer update
gedmo/doctrine-extensions` to `3.22.2` or newer resolves it.

## Plugin migration not running / not visible

The plugin uses the `Sylius\AdminMcpServerPlugin\Migrations` namespace. If it does not appear in `doctrine:migrations:list`, check that your `doctrine_migrations.yaml` includes the plugin's path:

```bash
php bin/console debug:config doctrine_migrations | grep -A5 "migrations_paths"
php bin/console doctrine:migrations:list | grep AdminMcpServer
```

## "Authorization Failed" - "User does not have API access"

The logged-in admin user lacks `ROLE_API_ACCESS`. Grant it:

```sql
UPDATE sylius_admin_user
SET roles = JSON_ARRAY_APPEND(roles, '$', 'ROLE_API_ACCESS')
WHERE email = 'api@example.com';
```

## MCP endpoint returns 401

All requests to `/_mcp` require a valid Bearer token. See [Authentication Flow](authentication.md).

## "Got new credentials, but sylius rejected them on reconnect"

This error appears in Claude Code after a successful OAuth browser login when the server is accessed through a public hostname that is not the default (`localhost` / `127.0.0.1`). This includes any tunnel service, a custom domain, or a staging/production URL.

The root cause is that `symfony/mcp-bundle` validates the `Host` header of every incoming request against a configurable allowlist. If the hostname is not on the list the bundle rejects the request, and Claude Code interprets the failure as rejected credentials.

**Fix: add your hostname to `mcp.http.allowed_hosts`.**

In your `config/packages/sylius_admin_mcp_server.yaml` (or any config file that contributes to the `mcp:` namespace), add:

```yaml
mcp:
    http:
        allowed_hosts:
            - 'your-public-hostname.example.com'
            - 'localhost'
            - '127.0.0.1'
```

Then clear the cache:

```bash
php bin/console cache:clear
```
