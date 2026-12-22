# ADR 0035: Outbound feed fetches check and pin every resolved address

- Status: Accepted; implemented (review fix). Amends 0031 and 0033.
- Date: 2026-12-14

## Context
Calendar, PDF and web feed addresses are typed in by staff, and a feed server chooses where its redirects go. `HttpClient::get()` relied on WordPress's `reject_unsafe_urls`, which has known gaps. It does not refuse link-local addresses (169.254.0.0/16, which includes cloud metadata services) or CGNAT addresses (100.64.0.0/10). It resolves only IPv4 (`gethostbyname`), so a host with a public A record and an internal AAAA record passes. It also does not pin the address it checked, so a DNS-rebinding name can point somewhere else by the time cURL connects. An internal https service's status code would then reach the source's last error, and its body would be parsed into review candidates.

## Decision
- On every hop (redirects are already followed by hand), `HttpClient::get()` resolves the host's A and AAAA records itself. It refuses the request unless every address is public. Not public means any of: PHP's private and reserved ranges (loopback, 0/8, 10/8, 172.16/12, 192.168/16, 169.254/16, 240/4, ::1, ::, fe80::/10, fc00::/7), plus 100.64/10, 198.18/15, 192.0.0/24, IPv4-mapped IPv6, NAT64 (64:ff9b::/96), 6to4 (2002::/16) and fec0::/10. A host with no address is refused too.
- cURL is then pinned to a vetted address with `CURLOPT_RESOLVE` through the `http_api_curl` action, so a second DNS answer cannot change the target.
- The check runs as the last `pre_http_request` filter, added only for the duration of the request. A request that another filter has already answered never reaches DNS (the integration checks serve their fixtures this way). Both hooks are added and removed around each request, like the mail queue's `phpmailer_init` hook, so the boot-time hook list does not change.
- `wp_safe_remote_get` with `reject_unsafe_urls`, https only, the 15-second deadline and the byte cap all stay.
- The error shown on the source is the same as before ("refused, unsafe or timed out"), so it says nothing about the internal network.

## Consequences
- A feed hosted on an address only reachable inside the hosting network cannot be added. None is expected.
- Pinning needs the cURL transport, which xneelo has. Under another transport the address check still applies, but rebinding is not prevented.
- AI and OCR `post()` calls go to fixed, configured provider hosts and are unchanged.
