Security model and protocol trust boundaries
============================================

Threat model at a glance
------------------------

Runwire can process input from untrusted peers, forward application
requests to remote services, reuse live sockets across operations and
spawn native worker processes. Review these boundaries independently:

* inbound bytes, headers, frames, datagrams and transport handshake;
* target hostnames, DNS answers, connected IP addresses and ports;
* certificate chain, peer hostname, SNI and ALPN;
* proxy credentials versus origin credentials;
* pool key/tenant isolation and cancellation ownership;
* file paths, worker environment, privilege and process limits;
* instrumentation that can leak request secrets.

All controls must fail closed when a required capability is missing.
Native HTTP/3 and WebTransport are unsupported; do not emulate either.

HTTP framing boundaries
-----------------------

The native HTTP/1 request and response parsers share a chunk-size decoder.
It checks the remaining body budget before accepting a chunk and validates
extension names, tokens, quoted values and escapes. Applications receive
only body bytes. A malformed chunk can follow a valid prefix, so commit
side effects only after successful message completion. Never reuse a
connection following a framing error.

Only spaces and horizontal tabs are optional whitespace around decimal
lengths. HTTP/2 additionally rejects surrounding whitespace in decoded
field values. Hosted adapters can validate only the metadata exposed by
the host. Raw framing remains the host's responsibility.

Mark HTTP representations and WebSocket messages eligible for compression
only after checking the complete payload. Leave secret-bearing messages
ineligible when an untrusted peer can influence their contents. Reuse
``HttpCompressionPolicy`` within the owning worker or route so its codec
and native memory admission limits cover concurrent exchanges.

Inbound defense in depth
------------------------

Set maximum request/header/body/frame sizes, connection and stream
concurrency, and timeouts appropriate to the workload. Use explicit
admission policies under hostile slow clients rather than letting
unbounded request objects accumulate. Reject malformed H1 framing,
H2 HPACK/CONTINUATION abuse,
invalid WebSocket masking and oversized UDP packets.

A syntactically valid request may still be malicious; application
authentication, authorization, rate limiting and business validation
remain application responsibilities.

Outbound SSRF prevention
------------------------

Untrusted URL strings are an SSRF attack surface. Validate schemes,
ports, hostnames and redirects before dialing. Decide which IP ranges
are permitted, and enforce this against the **actual connected IP**,
not only an initial DNS name. Resolve DNS off-loop and do not accept
an automatic downgrade if a target becomes forbidden or a required
TLS peer check fails.

Origin host identity must be retained through Happy Eyeballs address
selection. Neither a DNS answer nor a pool key hash proves tenant or
origin authorization.

TLS peer authentication
-----------------------

A verified HTTPS session requires the intended origin hostname,
trusted certificate chain, protocol policy and ALPN. Test failure
modes for wrong SAN, untrusted CA, missing OpenSSL, invalid ALPN,
expired or bad certificate, and cancellation mid-handshake.
Do not allow secure-client options to inherit unrelated global PHP
default SSL stream contexts.

Client certificates/private keys are confidential process resources.
Do not include raw key material, proxy authentication headers, bearer
tokens or signed cookies in exception traces or metrics labels.

Proxy trust boundaries
----------------------

.. code-block:: text

   Application authority (example.com)
          |
   HTTP CONNECT over cleartext proxy
          | -- proxy credentials belong to proxy only
          v
   Tunnel byte stream
          |
   TLS handshake to original hostname (verify chain, SNI, ALPN)
          v
   Verified HTTPS application session

For an HTTPS proxy, the outer TLS layer already occupies the PHP
stream transport. Runwire does not claim supported inner TLS-over-TLS
to a second HTTPS origin. It explicitly fails closed. HTTP CONNECT
success alone does not authenticate an HTTPS origin.

Pooling and credentials
-----------------------

`PoolIsolationKey` must distinguish origin, authority, tenant,
ALPN/TLS identity, trust roots and credentials policy revision, proxy
route and authentication revision. A session may be reused only after
it is fully quiescent, no unread bytes or goaway/close state remains,
and its lifetime owner has handed it off correctly.

Cross-tenant reuse, partially framed responses and suppressed stream
errors may cause authentication or data leakage. A connection reused
outside its validated trust context is an incident, not an
optimization.

Process, file and host boundaries
---------------------------------

Use a dedicated service user with the least privileges needed for
ports, certs and writable directories. Privilege dropping must
be deliberate and must occur in the intended worker context. A UID
transition initializes the target account's supplementary groups, verifies
the new effective GID before relinquishing UID privileges, and verifies
the final effective identity before readiness or application bootstrap.
A GID-only policy changes the primary group, not the UID or supplementary
groups; an already matching identity is a no-op, not a group sanitization.
Do not configure root as a security boundary. The native child closes
inherited supervisor control and readiness endpoints, while explicitly
prefork-bound listener ownership is retained. Inherited active reactor,
executor and connection-pool ownership is rejected. The subprocess launcher
configures only descriptors 0, 1 and 2, and stdio inheritance is explicit.
Portable PHP cannot guarantee closure of arbitrary extension/application
FDs or universal close-on-exec behavior; operators must create sensitive
resources post-fork or establish their own descriptor hygiene. A UID/GID
change does not revoke already-open descriptors or provide a sandbox.
Native process supervision needs POSIX/PCNTL; request-driven hosts
must not run arbitrary uncontrolled worker masters.

Off-loop filesystem operations remain subject to OS permissions,
traversal, symlinks and TOCTOU races. Moving an operation to a
subprocess does not sanitize its input or create a sandbox.

Adversarial verification
------------------------

.. list-table:: Security assurance evidence
   :header-rows: 1
   :widths: 32 68

   * - Domain
     - Verify
   * - TLS/ALPN
     - Wrong host, CA, negotiated protocol and absent extension fail closed
   * - DNS and connected IP
     - Allowed destinations enforced at lookup and socket verification
   * - HTTP parser
     - Malformed framing, oversized content and header budget rejections
   * - H2
     - Cancellation/reset storms, sibling isolation and HPACK bounds
   * - WebSocket
     - Unexpected subprotocol, mask direction, fragmentation and close control
   * - Proxy
     - Proxy credentials never forwarded; nested TLS unsupported and rejected
   * - Pool
     - Tenant/origin trust isolation and independent connection eviction
   * - Files
     - Caller directory policy and bounded IPC; no unadvertised durable write
   * - Workers
     - PID ownership, SIGKILL/reload recovery, no inherited live loop mutation

Executor requests authenticate exact JSON bytes with HMAC-SHA256, using a
distinct key for each worker generation and an implicit dispatch sequence.
A captured packet cannot be replayed to its original worker or another
generation. Dispatch order is independent of job identifiers so reserved
file sessions may bypass blocked general work. Rejected authentication does
not consume the sequence; authenticated malformed requests do. Replies
remain private-pipe, exact-job correlated; this is not an isolation boundary
against a compromised parent or operating-system process owner.

Run the PHPForge security matrix, host integration acceptance,
portable native probes and independent H2 reference tests on the
*same immutable source*. A green single unit test is not an assurance
certificate. Consult :doc:`performance-qa-handbook-3.0` for source
provenance and :doc:`connection-policies-3.0` for detailed proxy
policy behavior.

Incident-response fundamentals
------------------------------

If peer verification is bypassed, secrets leak across origins, or
sessions survive past their owner, prioritize containment: stop
admitting new work, revoke credentials if exposed, record affected
source revision/driver, and preserve nonsecret diagnostics for
reproduction. Do not log raw client tokens to make debugging easier.

Review the source API and perform a threat and
release-risk review before declaring 4.0 production certified.


Practical SSRF policy: what is rejected and when
------------------------------------------------

The optional ``OutboundAddressPolicy`` rejects private, reserved,
loopback, multicast and other non-global addresses. Use this when
an application accepts remote hostnames or URLs from customers.
It deliberately rejects even ``127.0.0.1``; use a separate trusted
internal-service policy when loopback access is an explicit requirement.

.. code-block:: php

   <?php

   declare(strict_types=1);

   use Infocyph\Runwire\Network\DialOptions;
   use Infocyph\Runwire\Network\OutboundAddressPolicy;

   $policy = new OutboundAddressPolicy();
   $policy->assertCandidate('8.8.8.8');

   $blocked = false;
   try {
       $policy->assertCandidate('127.0.0.1');
   } catch (RuntimeException $error) {
       $blocked = true;
   }
   if (!$blocked) {
       throw new LogicException('Forbidden private destination accepted');
   }

   $dialOptions = new DialOptions(
       connectTimeoutSeconds: 3.0,
       addressPolicy: $policy,
   );

``DialOptions::addressPolicy`` enforces the candidate restriction during
outbound TCP connection attempts and verifies the kernel-reported
**connected peer** before handing the socket to application code.
Checking only the hostname or a cached DNS answer would be insufficient
against rebinding and cross-network redirects. A resolver answer is limited
to 16 numeric candidates; malformed, oversized and ambiguous empty answers
fail without caching or starting sockets. A valid cached answer is still
checked by the numeric dialer for each new connection. Remote proxy
routing remains a trusted boundary: when a target IP policy is configured,
CONNECT/SOCKS require an approved numeric target, not remote DNS; the
proxy's ultimate routing cannot be independently verified by the client.
The above example is a
policy-construction check, not an actual network connection or proof of
the target's legitimacy. Inspect ``tests/OutboundAddressPolicyTest.php``
for IPv4, IPv6, mapped-IPv6 and hostile proxy failure cases. Standardized
IPv6 translation/tunneling prefixes (64:ff9b::/32, 2002::/16 and
2001:0::/32) are also denied by this conservative public-address guard;
network-specific translation prefixes require independent egress controls.
For an untrusted JWKS URL, use strict H1/H2 with the TCP address policy
and an exact URI allowlist.

Static-analysis trust boundary
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

The lower-level ``Dialer`` is intentionally capable of connecting to trusted
private or loopback services. An address and an application-selected socket
endpoint are not proof that a URL received from an untrusted party is safe.
For such inputs, applications must apply ``DialOptions::addressPolicy`` (or
another explicit authorization policy) **before** opening the connection.

At the audited PR #16 SHA ``f1c99ba``, the repository's Psalm configuration
uses a **file-scoped** ``TaintedSSRF`` exception for
``src/Network/Dialer.php``. That exception documents this deliberately general
socket primitive; it does not validate a hostname, authorize an endpoint,
or make arbitrary user input safe. All other files remain subject to the
configured taint-analysis checks. The exception must be reviewed for explicit
engineering approval before release and reconsidered when the analyzer can
model trusted/caller-authorized numeric endpoints precisely; do not widen it.
Tests in ``tests/OutboundAddressPolicyTest.php`` cover unsafe direct and
resolved candidates, IPv4/IPv6 canonicalization, and connected-peer mismatch.

**When not to use it:** internal service discovery often intentionally
needs private IPs. That requires a separate deliberately scoped policy
with tenant authorization, rather than disabling validation globally.


Verified TLS example and failure decisions
------------------------------------------

TLS identity is the **original hostname**, not whichever numeric
address Happy Eyeballs selected. A secure client must verify both
certificate chain and peer name; ALPN chooses the allowed application
protocol. Do not set ``verify_peer`` to false to work around a wrong
certificate.

.. code-block:: php

   <?php

   declare(strict_types=1);

   use Infocyph\Runwire\Network\DialOptions;
   use Infocyph\Runwire\Network\TlsClientOptions;

   $tls = new TlsClientOptions(
       peerName: 'example.com',
       alpnProtocols: ['h2', 'http/1.1'],
       handshakeTimeoutSeconds: 5.0,
   );
   $dial = new DialOptions(
       connectTimeoutSeconds: 5.0,
       tls: $tls,
   );

This builds a strict policy without opening a socket. Configure the
origin's trusted CA where required; the system trust store must be
available. A wrong SAN, missing OpenSSL, ALPN mismatch or expired
certificate is a connection failure, **not** permission to switch to
plaintext. The complete network tests are
``tests/TlsClientDialerTest.php`` and
``tests/VerifiedOriginalTargetTlsInteropTest.php``.


Lifecycle diagnostic boundary
-----------------------------

Startup, shutdown and request-reset aggregate exception messages expose only
fixed phase and failure-count information. The initiating caller can inspect
``getPrevious()`` and the typed failure lists; those original exceptions may
contain sensitive application data and must not be logged or serialized into
peer responses. Worker fatal logging emits bounded cause metadata, HTTP/2
GOAWAY uses a fixed error-code name, and diagnostic metrics accept fixed labels.
Executor task failure delivery remains a private owner-to-owner result, not a
public diagnostic channel. Applications must redact their own custom logging.
