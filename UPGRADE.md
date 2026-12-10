# UPGRADE FROM `0.2.1` TO `0.2.2`

## OAuth `https` redirect URIs are limited to an allowlist of hosts

Dynamic client registration is public, so the plugin no longer accepts an `https` redirect URI on any host. The host must be on an allowlist, which defaults to `claude.ai`, `claude.com` and `chatgpt.com`. The host must match exactly, so subdomains are not covered. Loopback `http` redirects (`localhost`, `127.0.0.1`, `[::1]`) and private-use schemes such as `cursor://` are still accepted.

If you connect a remote MCP client hosted elsewhere, add its host to the `SYLIUS_ADMIN_MCP_SERVER_OAUTH_ALLOWED_REDIRECT_HOSTS` environment variable. Setting the variable replaces the defaults, so list every host you need:

```dotenv
SYLIUS_ADMIN_MCP_SERVER_OAUTH_ALLOWED_REDIRECT_HOSTS=claude.ai,claude.com,chatgpt.com,mcp-client.example.com
```

A client already registered with a redirect URI outside the allowlist is rejected at the authorization endpoint (`400`) and at the token endpoint (`401`), and its refresh tokens stop working. Add the host to the allowlist, or connect the client again so it registers a new redirect URI.

Redirect URIs that contain a backslash or userinfo (`https://user@host/`), or that use the `ftp` scheme, are rejected as well.
