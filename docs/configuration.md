# Configuration Reference

## Disabling tool groups

You can selectively disable tool groups in `config/packages/sylius_admin_mcp_server.yaml`:

```yaml
imports:
    - { resource: "@SyliusAdminMcpServerPlugin/config/config.yaml" }

sylius_admin_mcp_server:
    tools:
        administrators: true
        products: true
        product_variants: true
        product_attributes: true
        product_options: true
        product_reviews: true
        product_taxons: true
        product_associations: true
        product_association_types: true
        taxons: true
        customers: true
        customer_groups: true
        addresses: true
        channels: true
        currencies: true
        exchange_rates: true
        locales: true
        countries: true
        payment_methods: true
        tax_categories: true
        tax_rates: true
        shipping_methods: true
        shipping_categories: true
        zones: true
        zone_members: true
        promotions: true
        coupons: true
        catalog_promotions: true
        shipments: true
        payments: true
        orders: true
        provinces: true
        product_images: true
        taxon_images: true
        mcp_resources: true
```

Set any group to `false` to exclude its tools from the MCP server.

## Allowed hosts

`symfony/mcp-bundle` validates the `Host` header of every incoming HTTP request against a configurable allowlist. By default only `localhost` and `127.0.0.1` are permitted. Any other hostname - a custom domain, a staging URL, or a public tunnel - must be explicitly added.

Add `mcp.http.allowed_hosts` to your `config/packages/sylius_admin_mcp_server.yaml`:

```yaml
# config/packages/sylius_admin_mcp_server.yaml
imports:
    - { resource: "@SyliusAdminMcpServerPlugin/config/config.yaml" }

mcp:
    http:
        allowed_hosts:
            - 'your-domain.com'
            - 'localhost'
            - '127.0.0.1'
```

Without this, MCP clients will complete the OAuth flow successfully but fail on the first request and report "Got new credentials, but sylius rejected them on reconnect."

## Allowed OAuth redirect hosts

OAuth clients register themselves anonymously, so the plugin only accepts `https` redirect URIs on hosts from an allowlist. Otherwise anyone could register a client that sends the authorization code to their own server. The host must match exactly, so subdomains are not covered. Loopback `http` redirects (`localhost`, `127.0.0.1`, `[::1]`) are always allowed. Private-use schemes such as `cursor://` have their own allowlist, described below.

Set the allowlist with the `SYLIUS_ADMIN_MCP_SERVER_OAUTH_ALLOWED_REDIRECT_HOSTS` environment variable, as a comma-separated list. The default covers the hosted clients the plugin supports out of the box:

```dotenv
# .env
SYLIUS_ADMIN_MCP_SERVER_OAUTH_ALLOWED_REDIRECT_HOSTS=claude.ai,claude.com,chatgpt.com
```

Setting the variable replaces the defaults, so list every host you need. A client already registered with a redirect URI outside the allowlist is rejected at the authorization and token endpoints, and it must register again.

## Allowed OAuth redirect schemes

Native clients receive the authorization code through a private-use scheme, for example `cursor://anysphere.cursor-retrieval/oauth/user-sylius/callback`. Some schemes do not belong to an MCP client at all: `microsoft-edge:https://attacker.example.com/` or `googlechromes://attacker.example.com/` open a browser on a remote address, which would send the authorization code to a foreign server despite the host allowlist. For that reason the plugin accepts a scheme other than `http` and `https` only when it is on an allowlist.

Set the allowlist with the `SYLIUS_ADMIN_MCP_SERVER_OAUTH_ALLOWED_REDIRECT_SCHEMES` environment variable, as a comma-separated list of scheme names without `://`:

```dotenv
# .env
SYLIUS_ADMIN_MCP_SERVER_OAUTH_ALLOWED_REDIRECT_SCHEMES=cursor
```

Setting the variable replaces the default, so list every scheme you need. Add only schemes that are handled by the MCP client itself. Schemes that run or display content in the browser (`javascript`, `data`, `file` and similar) are rejected even when listed, and listing `http` or `https` does not bypass the host rules.
