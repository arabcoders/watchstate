# Security Policy

## Reporting a vulnerability

Report security issues via [GitHub](https://github.com/arabcoders/watchstate/security/advisories/new).
Do not open a public issue.

Expect a reply within a few days, usually within hours. Include:

- The security impact.
- A working reproduction. We prefer a proof of concept in code, but detailed steps are acceptable.
- The WatchState release version shown in the WebUI.
- Relevant configuration with secrets removed.

Report security issues in Plex, Jellyfin, or Emby to the affected project. Report issues to WatchState when its
integration causes the vulnerability, it exposes functionality without the required authentication, or a supported
WatchState release bundles the affected component.

## Supported versions

Only the latest release is supported reports that cannot be reproduced on the latest will be closed.

## OIDC security boundaries

All accepted [OpenID Connect (OIDC)](guides/authentication.md#configure-oidc) identities use the existing `system.user`
account, which has full administrator permissions. WatchState does not create separate users or apply provider roles
or groups. Operators must restrict access to WatchState at the identity provider.

WatchState issues its own login token after OIDC login. Disabling an identity or ending its session at the provider
does not revoke an existing WatchState token. Signing out of WatchState clears the local browser session and does
not end the provider session.

## Reports we close

WatchState is an administrative application. The system administrator can manage the entire instance, including
its configuration, sync data, and media server connections.

We close reports that only describe the following behavior:

- First-user registration while no system account exists. This is the intended setup flow.
- An administrator managing configuration, credentials, or sync data, or accessing logs, backups, and
  [diagnostic reports](API.md#get-v1apisystemreport).
- A holder of the [instance API key](API.md#authentication) using administrative API routes. The key is not limited
  to webhook delivery.
- An authorized caller using the [URL Checker](API.md#post-v1apisystemurlcheck) to send HTTP requests from WatchState
  and read the responses. The tool intentionally accepts destinations on private networks.
- The [backend proxy](API.md#get-v1apibackendnameproxyurl) using stored credentials to send requests to a configured
  media server, including one on a private network.
- An administrator running WatchState commands through the [Web Console](API.md#post-v1apisystemcommand).
  It also allows shell commands when `WS_CONSOLE_ENABLE_ALL` is enabled.
- Passwordless administrator access through the [local-network trust settings](FAQ.md#i-have-external-auth-layer-how-to-disable-internal-auth).
  Auto-login is off by default. Operators who enable proxy trust are responsible for the forwarding header they trust.
- A successful external login granting access to the shared administrator account, as described in the
  [authentication guide](guides/authentication.md).
- The [public health check](API.md#get-v1apisystemhealthcheck) reporting that WatchState is running.
- The [webhook endpoint](guides/webhooks.md#webhook-url) accepting events without an API key when
  `WS_SECURE_API_ENDPOINTS` is off.

A report about these areas must show what protection failed. Examples include using the URL Checker without
authorization or running Web Console shell commands when shell access is disabled.

## Generated reports

We close AI-generated reports submitted without human verification immediately, even if the underlying finding is valid.

A person must independently review and reproduce the finding before submitting it. Include what you tested yourself,
what you observed, and the details required above. Generated analysis or scanner output alone does not meet this requirement.

We do not give attribution, acknowledgment, or credit for findings submitted without human review and verification.
