<?php

use App\Domain\Delivery\Outbound\DestinationAllowlist;
use App\Domain\Evidence\Sealing\SealCertificateDirectory;

return [

    /*
    |--------------------------------------------------------------------------
    | Health and readiness (Stage 1, issue #16)
    |--------------------------------------------------------------------------
    |
    | The detailed /health/ready body is only returned to callers who present
    | this bearer token or connect from an allowlisted CIDR. Everyone else
    | gets the HTTP status code and a bare {"status": ...} body, which is
    | enough for a load balancer without leaking operational detail.
    |
    */

    'health_token' => env('ESIGN_HEALTH_TOKEN'),

    'health_allow_cidrs' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('ESIGN_HEALTH_ALLOW_CIDRS', '127.0.0.1/32,::1/128'))
    ))),

    'health' => [
        // Queue lag thresholds, in seconds, based on the oldest pending job's
        // available_at timestamp.
        'queue_warn_seconds' => 120,
        'queue_fail_seconds' => 600,

        // Scheduler heartbeat thresholds, in seconds, based on a cache key a
        // scheduled task refreshes every minute (see routes/console.php).
        'scheduler_warn_seconds' => 180,
        'scheduler_fail_seconds' => 600,

        // Signing certificate expiry threshold, in days, for the signing-material probe.
        'cert_warn_days' => (int) env('ESIGN_HEALTH_CERT_WARN_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Document intake (Stage 2, issue #19)
    |--------------------------------------------------------------------------
    |
    | Limits applied to an uploaded PDF before anything else touches it. They
    | are enforced twice on purpose: the Form Request rejects an oversized body
    | before it is parsed, and the preflight parser re-checks the same ceiling
    | against the bytes it actually received.
    |
    | The defaults come from the measured cost table in docs/stage0/pdf-import.md
    | (roughly 0.03 ms/page preflight and 50 KB/page of peak memory on
    | text-dense pages). They are configuration, not an invariant, and are
    | expected to move once there is a corpus of real uploads.
    |
    | Decompression is bounded twice: `max_decoded_stream_bytes` bounds any one
    | stream, and `max_decompressed_bytes` bounds every stream in a document
    | added up. The aggregate one is the control. A per-stream ceiling alone is
    | not a budget: sixteen streams each just under it are sixteen times the
    | ceiling of retained memory from one small upload, which is the shape of
    | findings U-1 and U-2 in docs/security/review-2026-09.md.
    |
    | The time and memory budgets are backstops, not controls. They catch what
    | the byte and object budgets do not model, and they are set generously
    | because a symptom makes a poor gate: memory usage depends on everything
    | else the request has done, and a wall clock rejects a legitimate document
    | on a loaded host.
    |
    | Object-graph recursion depth is not separately configurable: the hazard
    | walk fixes its recursion depth at 32 and the parser refuses nesting past
    | 256. See App\Domain\Preparation\Preflight\PreflightLimits.
    |
    */

    'documents' => [
        // A disk *name*, resolved through config/filesystems.php. Code never
        // branches on the driver behind it, and it is never presigned.
        'disk' => env('ESIGN_DOCUMENTS_DISK', 'documents'),

        'max_bytes' => (int) env('ESIGN_DOCUMENTS_MAX_BYTES', 33_554_432),
        'workspace_original_bytes' => (int) env('ESIGN_WORKSPACE_ORIGINAL_BYTES', 10_737_418_240),
        'workspace_original_count' => (int) env('ESIGN_WORKSPACE_ORIGINAL_COUNT', 10_000),
        'max_pages' => (int) env('ESIGN_DOCUMENTS_MAX_PAGES', 500),
        // Pages in a whole document set, every member added up (issue #298).
        // Checked when an envelope is created, when a draft's set changes and
        // when a template version takes a set, so a sender is refused before
        // anyone is invited. Never re-checked after that: a set already sent
        // finalizes whatever this is now. 1,500 is what the shipped Docker
        // worker (512M) finalizes; see docs/operations/capacity.md. At least 1.
        'max_set_pages' => max(1, (int) env('ESIGN_DOCUMENTS_MAX_SET_PAGES', 1_500)),
        'max_objects' => (int) env('ESIGN_DOCUMENTS_MAX_OBJECTS', 100_000),
        // At most 32 MiB, and not 0. The PDF import engine re-reads every
        // document under that fixed per-stream ceiling and cannot be given
        // another, so the assembler refuses any value it could not keep.
        'max_decoded_stream_bytes' => (int) env('ESIGN_DOCUMENTS_MAX_DECODED_STREAM_BYTES', 33_554_432),

        // Every decoded stream in one document, added up. 8x the upload ceiling:
        // large enough that no legitimate document reaches it (Flate content
        // streams expand by roughly an order of magnitude, and DCT/JPX image
        // payloads are handed back untouched), small enough that the whole
        // budget still fits inside the 512 MB `memory_limit` the shipped
        // php.ini sets. 20x would be 640 MiB and could never bind before the
        // process died, which is the failure this ceiling exists to prevent.
        'max_decompressed_bytes' => (int) env('ESIGN_DOCUMENTS_MAX_DECOMPRESSED_BYTES', 268_435_456),

        // Backstops. Checked between units of work while the document is read,
        // for the cases the byte and object budgets do not catch. 0 disables.
        'preflight_time_budget_seconds' => (float) env('ESIGN_DOCUMENTS_PREFLIGHT_TIME_BUDGET_SECONDS', 30),
        'preflight_memory_budget_bytes' => (int) env('ESIGN_DOCUMENTS_PREFLIGHT_MEMORY_BUDGET_BYTES', 268_435_456),

        // Hard, process-level limits on every document read (docs/adr/0006). The
        // backstops above are checked by code that reports its work; a read in a
        // child process is also stopped by the runtime itself, whether or not the
        // loop it is in reports anything.
        'isolation' => [
            // auto: a child process where this host can start one, in-process
            // otherwise (esign:doctor warns). process: always a child; a host that
            // cannot start one refuses to read documents. in_process: the backstops
            // above only.
            'mode' => env('ESIGN_DOCUMENTS_ISOLATION', 'auto'),

            // The PHP *CLI* the child runs under. Under a web SAPI, PHP_BINARY names
            // the FPM/LSAPI handler, not a CLI, and on shared hosting the two can be
            // different installations — so name it explicitly there. Empty: look for
            // one, and under `auto` fall back to in-process if none can be run.
            'php_binary' => env('ESIGN_DOCUMENTS_ISOLATION_PHP_BINARY', ''),

            // Added to the memory and time backstops to form the child's hard limits,
            // so the backstop still trips first and names the ceiling, and the hard
            // limit only fires for work nothing reported.
            'memory_headroom_bytes' => (int) env('ESIGN_DOCUMENTS_ISOLATION_MEMORY_HEADROOM_BYTES', 67_108_864),
            'time_headroom_seconds' => (float) env('ESIGN_DOCUMENTS_ISOLATION_TIME_HEADROOM_SECONDS', 5),
        ],

        // The MIME types the upload Form Request accepts, checked against the
        // file's sniffed type rather than its name or its declared header. This
        // is a first gate only; preflight then parses the document for real.
        'allowed_mimetypes' => ['application/pdf'],

        'normalization' => [
            // Rebuild every accepted document through the importer before it
            // becomes the review revision.
            //
            // Off by default, and that default is a fidelity decision rather
            // than a performance one: tc-lib-pdf 8.73 drops annotations and
            // /UserUnit on import and emits fresh document identifiers each run
            // (docs/stage0/pdf-import.md, findings 2, 3 and 6). Rebuilding a
            // document that needs no rebuilding would therefore lose content
            // and produce a review revision that cannot be reproduced from the
            // original. With it off, the review revision is the original bytes
            // and carries the original digest.
            //
            // The switch exists because normalization steps that genuinely have
            // to run before review — AcroForm flattening is the expected first
            // one — need this path to be built and tested, not invented later.
            // Whatever it does is recorded on the revision and disclosed to the
            // sender; see docs/preparation/documents.md.
            'rebuild_pages' => filter_var(
                env('ESIGN_DOCUMENTS_NORMALIZE_REBUILD_PAGES', false),
                FILTER_VALIDATE_BOOLEAN
            ),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Service seal material
    |--------------------------------------------------------------------------
    |
    | The organizational seal applied to an executed PDF. It is the service's
    | own certificate, never a per-signer certificate: humans provide
    | electronic signatures/assent, and the service then seals the result.
    |
    | The paths point at key material kept outside the repository, image
    | layers, document storage, and logs. Absent, unreadable, expired, or
    | mismatched material is an error at seal time, never a silent skip.
    |
    */

    'seal' => [
        // Versioned identifier for the material below, recorded on every
        // artifact so an old document stays verifiable after a rotation.
        'key_id' => env('ESIGN_SEAL_KEY_ID', ''),

        // PEM X.509 certificate of the service seal.
        'certificate_path' => env('ESIGN_SEAL_CERTIFICATE_PATH', ''),

        // PEM private key matching the certificate above.
        'private_key_path' => env('ESIGN_SEAL_PRIVATE_KEY_PATH', ''),

        // Passphrase for an encrypted private key; empty for an unencrypted one.
        'private_key_passphrase' => env('ESIGN_SEAL_PRIVATE_KEY_PASSPHRASE', ''),

        // Optional PEM bundle holding the chain above the seal certificate,
        // leaf first. Embedded in the CMS so a relying party can build a path.
        'chain_path' => env('ESIGN_SEAL_CHAIN_PATH', ''),

        // CMS digest algorithm. sha256, sha384, and sha512 are accepted; SHA-1
        // is not offered.
        'digest_algorithm' => env('ESIGN_SEAL_DIGEST_ALGORITHM', 'sha256'),

        /*
        | How the send gate learns that the seal material is usable (issue #37).
        |
        | `local` (default): the process that sends opens the material itself.
        | Right wherever every role shares one filesystem (cPanel, a single host).
        |
        | `attested`: the worker, the only role the key is mounted into in the
        | Docker layout, opens it and records the outcome
        | (`esign:seal:attest`, at worker start and every five minutes on the
        | queue). The send gate accepts that record only while it is fresh and
        | the certificate is still valid; anything else refuses to send.
        | docs/operations/deploy-docker.md, "Seal readiness".
        */
        'readiness' => env('ESIGN_SEAL_READINESS', 'local') === 'attested' ? 'attested' : 'local',
        'readiness_max_age_minutes' => max(1, (int) env('ESIGN_SEAL_READINESS_MAX_AGE_MINUTES', 15)),

        /*
        | Certificates of key versions this deployment has retired.
        |
        | Sealing always uses the active key above. Verification cannot: an
        | artifact records the key id that sealed it and keeps it forever, so
        | after a rotation this deployment holds documents whose key id is no
        | longer the active one. Those certificates live here, and
        | App\Domain\Evidence\Sealing\SealCertificateDirectory resolves an
        | artifact's recorded key id through this list.
        |
        | Certificates only. Verifying never needs — and must never be given —
        | a retired private key; the private half should already have been
        | destroyed on the schedule the key policy sets.
        |
        | Compact form, comma-separated, fields separated by "|":
        |
        |   ESIGN_SEAL_RETIRED_KEYS="seal-2026-a|/srv/esign-keys/2026-01/seal.crt|/srv/esign-keys/2026-01/chain.crt,seal-2025-a|/srv/esign-keys/2025-01/seal.crt"
        |
        | The chain path is optional. See docs/operations/seal-key-management.md
        | for why this is an environment list rather than a directory scan.
        */
        'retired_keys' => SealCertificateDirectory::parseEnvironment(
            env('ESIGN_SEAL_RETIRED_KEYS')
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | RFC 3161 timestamp authority (PAdES B-T)
    |--------------------------------------------------------------------------
    |
    | An unset URL means the deployment can only produce B-B. Requesting B-T
    | without a configured, reachable, and valid TSA is an error: there is no
    | downgrade path from B-T to B-B.
    |
    | The destination is validated before the request leaves the process:
    | HTTPS by default, no credentials in the URL, no redirects followed, and
    | no host that resolves to a private, loopback, link-local, or otherwise
    | reserved address.
    |
    */

    'tsa' => [
        // Example: https://freetsa.org/tsr
        'url' => env('ESIGN_TSA_URL', ''),

        // Transport timeout in seconds for the timestamp request.
        'timeout' => (int) env('ESIGN_TSA_TIMEOUT', 15),

        // Some widely used public TSAs (DigiCert among them) publish an
        // RFC 3161 endpoint over plaintext HTTP only. The timestamp token is
        // signed and nonce-matched, so integrity does not rest on TLS, but the
        // document digest travels in the clear; opting in is deliberate.
        'allow_plaintext_http' => filter_var(
            env('ESIGN_TSA_ALLOW_PLAINTEXT_HTTP', false),
            FILTER_VALIDATE_BOOLEAN
        ),

        // A TSA that still names its certificate with the RFC 2634
        // signing-certificate (v1) attribute is SHA-1 by definition and is
        // refused without this. It relaxes the token check only, never the
        // document signature.
        'allow_sha1_token' => filter_var(
            env('ESIGN_TSA_ALLOW_SHA1_TOKEN', false),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery: outbound destinations and the webhook outbox (Stage 4, issue #34)
    |--------------------------------------------------------------------------
    |
    | Every outbound request to a stored URL — a webhook endpoint, the RFC 3161
    | timestamp authority — passes App\Domain\Delivery\Outbound\DestinationPolicy
    | first: HTTPS only, no credentials in the URL, no redirects followed, and no
    | host that resolves to a loopback, private, link-local, carrier-grade-NAT, or
    | otherwise reserved address.
    |
    | The allowlist below is the ONLY way past the private-address and plaintext
    | refusals, and it is deployment configuration: a workspace administrator who
    | can create a webhook endpoint cannot use it to aim delivery at the instance's
    | own metadata service. Compact form, comma-separated:
    |
    |   ESIGN_DELIVERY_ALLOWLIST="consumer.internal.example|private|plaintext,10.8.0.0/24|private"
    |
    */

    'delivery' => [

        'destination_allowlist' => DestinationAllowlist::parseEnvironment(
            env('ESIGN_DELIVERY_ALLOWLIST')
        ),

        'webhooks' => [
            // Response deadline for one delivery attempt, in seconds. The
            // compatibility profile documents 5 s; ours is configurable.
            'timeout' => (int) env('ESIGN_WEBHOOK_TIMEOUT', 5),
            'connect_timeout' => (int) env('ESIGN_WEBHOOK_CONNECT_TIMEOUT', 5),

            // Queue the delivery and dispatch jobs run on.
            'queue' => env('ESIGN_WEBHOOK_QUEUE', 'default'),

            // Backoff between attempts, in seconds, applied after attempt 1, 2, …
            // in order. An attempt past the end of the list is not made: the
            // delivery is exhausted. Seven attempts over ~40 h by default.
            'retry_delays' => array_values(array_filter(array_map(
                'intval',
                explode(',', (string) env('ESIGN_WEBHOOK_RETRY_DELAYS', '60,300,1800,7200,43200,86400'))
            ), fn (int $seconds): bool => $seconds > 0)),

            // Fraction of each delay applied as +/- jitter, so a receiver that
            // dropped every endpoint at once does not get every retry at once.
            'retry_jitter' => (float) env('ESIGN_WEBHOOK_RETRY_JITTER', 0.1),

            // Consecutive exhausted or terminally failed events before the
            // endpoint is auto-disabled with a visible reason. The compatibility
            // profile documents 50; ours is lower and configurable.
            'auto_disable_after' => (int) env('ESIGN_WEBHOOK_AUTO_DISABLE_AFTER', 10),

            // How long a rotated-out secret keeps verifying, in hours.
            'secret_rotation_grace_hours' => (int) env('ESIGN_WEBHOOK_ROTATION_GRACE_HOURS', 168),

            // Bytes of a receiver's response body retained for diagnosis, after
            // redaction. Never the whole body.
            'response_excerpt_bytes' => 1024,

            'user_agent' => 'BWH-eSign-Webhooks/1',

            // Age of the oldest overdue delivery, in seconds, at which the
            // webhook-backlog health probe warns and then fails.
            'backlog_warn_seconds' => (int) env('ESIGN_WEBHOOK_BACKLOG_WARN_SECONDS', 300),
            'backlog_fail_seconds' => (int) env('ESIGN_WEBHOOK_BACKLOG_FAIL_SECONDS', 1800),
        ],

        /*
        | The delivery relay, `esign:delivery:relay`, scheduled every minute in
        | routes/console.php. The queue jobs dispatched after each commit are
        | the fast path; the relay reads the durable rows and recovers what a
        | lost job left behind: events never fanned out, attempts and messages
        | whose job vanished, retries whose successor was never written, and
        | envelope events whose mail was never written. docs/delivery/webhooks.md
        | and docs/delivery/mail.md, "Durability".
        |
        | `lease_seconds` is how long a dispatched job is presumed alive before
        | its row counts as stranded (minimum 60). It is also how long a worker's
        | claim on an attempt holds, so it must comfortably exceed one attempt:
        | the webhook timeouts above, or one SMTP/API hand-off. Lowering it
        | speeds recovery and costs only redundant jobs, which the claims turn
        | into no-ops.
        |
        | `batch` bounds each category per pass, so a large backlog drains over
        | a few minutes rather than in one long run. `retry_lookback_hours` is
        | how far back the relay looks for a failed attempt whose successor was
        | never written; this release writes the two together, so only rows
        | from an earlier release can be in that state.
        */
        'relay' => [
            'lease_seconds' => (int) env('ESIGN_DELIVERY_RELAY_LEASE_SECONDS', 300),
            'batch' => (int) env('ESIGN_DELIVERY_RELAY_BATCH', 200),
            'retry_lookback_hours' => (int) env('ESIGN_DELIVERY_RELAY_RETRY_LOOKBACK_HOURS', 168),
            // Send attempts after which the relay gives a stranded message up as failed rather
            // than dispatching it again: a message whose workers keep stopping without an
            // outcome is otherwise re-sent every lease, forever.
            'mail_attempt_ceiling' => (int) env('ESIGN_DELIVERY_RELAY_MAIL_ATTEMPT_CEILING', 10),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound mail (Stage 4, issue #35)
    |--------------------------------------------------------------------------
    |
    | Every transactional message goes through the outbox in
    | App\Domain\Delivery\Mail. The states it records are deliberately
    | distinct: `queued` means the row exists, `sent_to_provider` means a
    | transport accepted the bytes, and only `delivered` — which can arrive
    | only from provider feedback — means a mailbox took it. Nothing in this
    | file lets a logged message be counted as a delivered one; see
    | docs/delivery/mail.md.
    |
    */

    'mail' => [
        // Attempts per message, and the pause before each retry in seconds.
        // The backoff list is consumed positionally; the last value repeats.
        'tries' => (int) env('ESIGN_MAIL_TRIES', 5),

        'backoff' => array_values(array_filter(array_map(
            static fn (string $value): int => (int) trim($value),
            explode(',', (string) env('ESIGN_MAIL_BACKOFF', '60,300,900,3600'))
        ))),

        // Named queue for send jobs, so mail never sits behind sealing work.
        'queue' => env('ESIGN_MAIL_QUEUE', 'mail'),

        /*
        | Brevo posts transactional events to POST /webhooks/mail/brevo. It
        | signs nothing, so the only thing standing between the endpoint and
        | the internet is this shared token, compared with hash_equals. An
        | empty token disables the endpoint rather than opening it.
        */
        'brevo_webhook_token' => env('ESIGN_MAIL_BREVO_WEBHOOK_TOKEN', ''),

        /*
        | SES publishes feedback through SNS, and POST /webhooks/mail/ses
        | verifies the SNS signature with aws/aws-php-sns-message-validator
        | before anything reaches a mail row. See docs/delivery/mail.md.
        |
        | `topic_arns` is the allowlist and it is the switch: with nothing in
        | it the endpoint binds RejectingSnsMessageVerifier and refuses every
        | message, so an unconfigured deployment fails closed. A topic ARN is
        | not a secret — it is in console URLs and CloudTrail — so this is a
        | routing decision, not the authentication; the signature is.
        |
        | `ESIGN_MAIL_SES_TOPIC_ARNS` is comma-separated. The older singular
        | `ESIGN_MAIL_SES_TOPIC_ARN` is still read, so an existing .env keeps
        | working.
        */
        'ses' => [
            'topic_arns' => array_values(array_filter(
                array_map(
                    static fn (string $arn): string => trim($arn),
                    explode(',', (string) env(
                        'ESIGN_MAIL_SES_TOPIC_ARNS',
                        (string) env('ESIGN_MAIL_SES_TOPIC_ARN', '')
                    ))
                ),
                static fn (string $arn): bool => $arn !== ''
            )),

            /*
            | Confirming an SNS subscription is an outbound request to a URL
            | that arrived in a request body, and it is what makes this
            | deployment start receiving a topic's traffic. Off by default:
            | an operator confirms the subscription in the SNS console once,
            | which is a deliberate act by someone who can see what they are
            | subscribing to. Turn it on for an automated deployment that
            | recreates its topic subscription, and understand that a verified
            | message from an allowlisted topic can then make the application
            | call AWS.
            */
            'auto_confirm_subscriptions' => filter_var(
                env('ESIGN_MAIL_SES_AUTO_CONFIRM_SUBSCRIPTIONS', false),
                FILTER_VALIDATE_BOOLEAN
            ),

            /*
            | SNS still signs some messages with SignatureVersion 1, which is
            | SHA-1. Refused unless this is on, because a signature scheme
            | whose hash has practical collisions is not evidence. AWS
            | publishes a per-topic SignatureVersion setting; set it to 2 on
            | the topic rather than turning this on.
            */
            'allow_signature_version_1' => filter_var(
                env('ESIGN_MAIL_SES_ALLOW_SIGNATURE_VERSION_1', false),
                FILTER_VALIDATE_BOOLEAN
            ),

            /*
            | A signature stays valid forever, so a captured notification can
            | be replayed to walk a message's state. Messages outside this
            | window either side of now are refused. AWS's own guidance is one
            | hour; 15 minutes is enough for clock skew and SNS retries.
            */
            'replay_window_seconds' => (int) env('ESIGN_MAIL_SES_REPLAY_WINDOW_SECONDS', 900),

            /*
            | Signing certificates are cached by URL so a notification flood is
            | not also a certificate-fetch flood against AWS. SNS rotates the
            | certificate rarely and publishes a new URL when it does, so a
            | long TTL costs nothing.
            */
            'certificate_cache_ttl_seconds' => (int) env('ESIGN_MAIL_SES_CERT_CACHE_TTL_SECONDS', 3600),

            /*
            | Refusals are recorded, not swallowed — but this is an
            | unauthenticated POST surface, so one row per reason per window,
            | not one row per hostile request.
            */
            'refusal_record_window_seconds' => (int) env('ESIGN_MAIL_SES_REFUSAL_WINDOW_SECONDS', 300),
        ],

        // Backlog thresholds for the mail_backlog readiness probe: the age in
        // seconds of the oldest message still `queued`, and the number of
        // messages that reached `failed` in the last 24 hours.
        'backlog_warn_seconds' => (int) env('ESIGN_MAIL_BACKLOG_WARN_SECONDS', 300),
        'backlog_fail_seconds' => (int) env('ESIGN_MAIL_BACKLOG_FAIL_SECONDS', 1800),
        'failed_warn_count' => (int) env('ESIGN_MAIL_FAILED_WARN_COUNT', 1),
        'failed_fail_count' => (int) env('ESIGN_MAIL_FAILED_FAIL_COUNT', 25),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cron-driven bounded queue worker (Stage 5, issue #39)
    |--------------------------------------------------------------------------
    |
    | Defaults for `esign:queue:work-bounded` (App\Domain\Delivery\Queue\Console\
    | WorkBoundedCommand), the cPanel/shared-hosting substitute for a persistent
    | queue daemon: cron invokes it every minute, it takes a database-backed
    | lease so an overlapping tick never runs a second worker, and it bounds
    | itself with `queue:work --stop-when-empty --max-time --max-jobs`.
    |
    | `lease_ttl` MUST exceed `max_time` plus the longest job's own timeout.
    | `--max-time` only stops queue:work *between* jobs — a job already running
    | when the clock expires is not interrupted (docs/HANDOFF.md section 13) —
    | so a lease that expired at exactly `max_time` would let a second cron
    | tick declare the still-finishing worker stale and start a second one.
    | The gap between `max_time` and `lease_ttl` is the safety margin for
    | "still legitimately working the last job", not slack to be tightened.
    |
    */

    'queue' => [
        'max_time' => (int) env('ESIGN_QUEUE_MAX_TIME', 50),
        'max_jobs' => (int) env('ESIGN_QUEUE_MAX_JOBS', 100),

        // Megabytes. queue:work stops after the job it is running once the
        // process has used more than this, exiting 12; the next cron tick
        // starts a fresh process. Laravel's own default.
        'memory' => (int) env('ESIGN_QUEUE_MEMORY', 128),

        // Seconds. Default 15 minutes: comfortably longer than max_time plus
        // the longest sealing job's own timeout, so a live worker's lease
        // never goes stale mid-job.
        'lease_ttl' => (int) env('ESIGN_QUEUE_LEASE_TTL', 900),

        // Seconds between lease heartbeats while the worker runs. Heartbeats
        // are taken between jobs (Illuminate\Queue\Events\Looping), so a
        // single job that runs longer than this never gets an extra
        // heartbeat mid-flight; that is the same "not a hard per-job
        // interrupt" limit as max_time.
        'heartbeat' => (int) env('ESIGN_QUEUE_HEARTBEAT', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | cPanel / shared-hosting profile (Stage 5, issue #39)
    |--------------------------------------------------------------------------
    |
    | Read by `esign:doctor`. `web_php_version` names the PHP version the
    | account's web vhost actually runs (e.g. from the ea-phpNN handler in
    | public/.htaccess) so the diagnostic can compare it against the CLI
    | binary it is running under; the two can and do drift on cPanel when the
    | account default PHP differs from the version artisan is invoked with
    | (see htaccess-append.txt). Leave blank to skip that comparison.
    |
    | The memory/time minimums are this diagnostic's own proposal, not a
    | figure stated elsewhere in the repository: nothing in
    | docs/evidence/finalization.md sets a floor, so 512M / 300s is a
    | conservative estimate for sealing a large synthetic PDF and is
    | documented as a proposal in docs/operations/cpanel.md, not a measured
    | requirement.
    |
    */

    'cpanel' => [
        'web_php_version' => env('ESIGN_CPANEL_WEB_PHP_VERSION', ''),
        'min_memory_bytes' => (int) env('ESIGN_CPANEL_MIN_MEMORY_BYTES', 512 * 1024 * 1024),
        'min_execution_seconds' => (int) env('ESIGN_CPANEL_MIN_EXECUTION_SECONDS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signing lifecycle timing (Stage 4, issues #34 and #35)
    |--------------------------------------------------------------------------
    |
    | Read by the scheduled commands in App\Domain\Delivery\Events. Both are
    | measured from a fact on the row rather than from when the scheduler last
    | ran, so an extra run of `esign:signing:remind` sends nothing extra. See
    | docs/delivery/envelope-events.md.
    |
    | These two keys used to live in a second, separate 'signing' => [...]
    | array further down this file. PHP array literals silently let a later
    | key win, so that second array was overwriting this one outright and
    | reminder_after_hours/reminder_interval_hours could never be set from
    | the environment in a real deployment (only test suites that call
    | Config::set() directly happened to bypass the bug). Both groups are
    | merged into the one 'signing' array below; see the guest-access
    | doc-comment there for the rest of the keys.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Authentication mode (Stage 1, issues #12 and #13)
    |--------------------------------------------------------------------------
    |
    | Which sign-in surface this deployment exposes. See
    | App\Domain\Identity\Enums\AuthMode and docs/operations/bootstrap.md.
    |
    |   auto   Single sign-on when an OAuth client has been issued for this
    |          application, standalone password login when it has not. The
    |          default, because an unconfigured install has to be able to
    |          start.
    |   sso    Always single sign-on. A missing setting is then an outage
    |          (503) rather than a silent fall back to a password form, which
    |          is what a deployment that means to use a provider wants.
    |   local  Always standalone password login, even where an OAuth client
    |          is configured.
    |
    | Routes are registered per mode, so run `php artisan route:clear` after
    | changing this on a deployment that caches routes.
    |
    */

    'auth_mode' => env('ESIGN_AUTH_MODE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Drafting: Markdown and LaTeX rendered to PDF
    |--------------------------------------------------------------------------
    |
    | A draft is a Markdown or LaTeX source with `{{ variable }}` placeholders,
    | rendered to a PDF that then goes through the same intake as an upload
    | (docs/preparation/drafting.md).
    |
    | Off unless switched on. Rendering runs a TeX engine over text a
    | workspace member wrote, so a deployment opts in once the engines are
    | installed and it has read what the sandbox does and does not confine.
    |
    | The binaries are absolute paths and are never looked up on PATH. A
    | format whose engine is missing is refused by name, never rendered by
    | something else. Only Pandoc and pdfTeX are offered; LuaLaTeX, XeLaTeX
    | and Tectonic are left out on purpose (DraftEngine says why).
    |
    | `prlimit` (util-linux) caps the size of any file an engine writes.
    | Empty to go without; the deadline then bounds it alone, and
    | `php artisan esign:drafting:engines` says so.
    |
    */

    'drafting' => [
        'enabled' => (bool) env('ESIGN_DRAFTING_ENABLED', false),

        'binaries' => [
            'pandoc' => (string) env('ESIGN_DRAFTING_PANDOC', '/usr/bin/pandoc'),
            'pdflatex' => (string) env('ESIGN_DRAFTING_PDFLATEX', '/usr/bin/pdflatex'),
            'env' => (string) env('ESIGN_DRAFTING_ENV', '/usr/bin/env'),
            'prlimit' => (string) env('ESIGN_DRAFTING_PRLIMIT', '/usr/bin/prlimit'),
            // Landlock confinement (util-linux 2.40+). Required: nothing renders without it.
            'setpriv' => '/usr/bin/setpriv',
        ],

        // PATH inside the sandbox: where pdfTeX finds its helpers (kpsewhich,
        // mktexpk) and Pandoc finds nothing it needs.
        'path' => (string) env('ESIGN_DRAFTING_PATH', '/usr/local/bin:/usr/bin:/bin'),

        // Each render gets a fresh directory under this one, removed afterwards.
        'work_path' => (string) env('ESIGN_DRAFTING_WORK_PATH', storage_path('app/drafting')),

        // Wall-clock seconds for one engine run, after which it is killed.
        'timeout_seconds' => (int) env('ESIGN_DRAFTING_TIMEOUT_SECONDS', 30),

        // pdfTeX runs twice by default, so references and page totals resolve.
        'latex_passes' => (int) env('ESIGN_DRAFTING_LATEX_PASSES', 2),

        'max_source_bytes' => (int) env('ESIGN_DRAFTING_MAX_SOURCE_BYTES', 262_144),
        'max_value_bytes' => (int) env('ESIGN_DRAFTING_MAX_VALUE_BYTES', 4_096),
        // The source with every value filled in and escaped, checked before it is built.
        'max_expanded_bytes' => (int) env('ESIGN_DRAFTING_MAX_EXPANDED_BYTES', 1_048_576),
        'max_output_bytes' => (int) env('ESIGN_DRAFTING_MAX_OUTPUT_BYTES', 20_971_520),

        // The prlimit ceiling on any one file the engine writes.
        'max_file_bytes' => (int) env('ESIGN_DRAFTING_MAX_FILE_BYTES', 104_857_600),
    ],

    /*
    |--------------------------------------------------------------------------
    | Native API (Stage 5, issue #41)
    |--------------------------------------------------------------------------
    |
    | Failed service-credential authentications a single client address may
    | make in one minute before the surface stops answering it.
    |
    | Failures only. A working integration never reaches this ceiling, because
    | a successful authentication is not counted, so the limit can be low
    | enough to matter without a legitimate caller's throughput depending on
    | it. What it bounds is an unauthenticated caller hammering the surface:
    | each attempt costs a query and a warning log line, and nothing else in
    | the stack says no (docs/security/review-2026-09.md finding A-1).
    |
    | It is not what stops a secret being guessed — 43 characters from a
    | 36-character alphabet does that — and it is not a substitute for a rate
    | limit at the edge. Set to 0 to switch it off where an edge proxy already
    | owns this.
    |
    */

    'api' => [
        'auth_failures_per_minute' => (int) env('ESIGN_API_AUTH_FAILURES_PER_MINUTE', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP endpoint (issue #240)
    |--------------------------------------------------------------------------
    |
    | `POST /api/v1/mcp`: an MCP server whose tools are operations of the
    | native API, called in-process with the caller's own service credential
    | (docs/api/mcp-v1.md).
    |
    | `enabled` is the kill switch. Off, every MCP route answers 404 as if it
    | did not exist; the REST API is untouched either way. On by default,
    | because the endpoint is unreachable until an operator issues a
    | credential holding `mcp:use`, which no credential issued before this
    | release holds.
    |
    | `allowed_origins` lists the browser origins (`https://app.example.test`,
    | exact, no wildcards) allowed to call the endpoint. Empty refuses every
    | browser `Origin`, which is right for the desktop and command-line
    | clients a service credential is for; a request with no `Origin` header
    | is not a browser and is unaffected. The Host the request names must be
    | the one in APP_URL in any case.
    |
    | The byte limits bound one JSON-RPC message in and one response out.
    |
    | `limits` (issue #243) bound `tools/call` per caller: a service
    | credential's own allowance, or a person's, shared by every OAuth client
    | they have connected (App\Domain\Integration\Mcp\ToolCallLimits). Every
    | call counts against `tool_calls_per_minute`; the tools that email people
    | (send, cancel, resend) also against `send_calls_per_hour`. A call over
    | either is refused with the REST API's 429 body and Retry-After. 0 turns a
    | limit off. The REST API is not limited by these.
    |
    | `log_channel` is where each tool call's log line goes (tool, outcome,
    | duration, request id, idempotency outcome, caller kind, workspace, and
    | opaque references to an OAuth caller's person, connection and token;
    | never arguments or results); null is the default channel.
    |
    | Each workspace can also switch the endpoint off for its own callers
    | ("MCP access" on its Settings page, App\Domain\Identity\Agents\
    | McpAccessSetting); `enabled` here is the switch for the whole instance.
    |
    */

    'mcp' => [
        'enabled' => (bool) env('ESIGN_MCP_ENABLED', true),
        'allowed_origins' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ESIGN_MCP_ALLOWED_ORIGINS', ''))
        ))),
        'max_request_bytes' => (int) env('ESIGN_MCP_MAX_REQUEST_BYTES', 262_144),
        'max_response_bytes' => (int) env('ESIGN_MCP_MAX_RESPONSE_BYTES', 4_194_304),
        'limits' => [
            'tool_calls_per_minute' => (int) env('ESIGN_MCP_TOOL_CALLS_PER_MINUTE', 120),
            'send_calls_per_hour' => (int) env('ESIGN_MCP_SEND_CALLS_PER_HOUR', 30),
        ],
        'log_channel' => env('ESIGN_MCP_LOG_CHANNEL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Agent send requests (issue #252)
    |--------------------------------------------------------------------------
    |
    | An agent that may not send asks to instead, and a person approves or
    | declines the request in the app (App\Domain\Integration\SendRequests\
    | SendRequests). `send_request_ttl_hours` is how long a request waits
    | before it lapses: seven days by default. Reads report a request past its
    | time as `expired` at once; `esign:agents:settle-send-requests`, run
    | hourly by the scheduler, records it.
    |
    */

    'agents' => [
        'send_request_ttl_hours' => (int) env('ESIGN_AGENT_SEND_REQUEST_TTL_HOURS', 168),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response security headers (Stage 5, issue #41)
    |--------------------------------------------------------------------------
    |
    | `Strict-Transport-Security` max-age, in seconds, emitted by
    | App\Http\Middleware\SecurityHeaders on requests that arrived over TLS.
    | Zero switches the header off, which is the right setting where a reverse
    | proxy already owns it. `includeSubDomains` is deliberately not offered
    | here; see the middleware's docblock.
    |
    */

    'security' => [
        'hsts_max_age' => (int) env('ESIGN_HSTS_MAX_AGE', 31_536_000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Visual field editor (Stage 2, issue #22)
    |--------------------------------------------------------------------------
    |
    | Prefill variable names the sending context can resolve, offered as
    | suggestions in the editor and checked against a field's
    | `prefill.variable`.
    |
    | Empty by default, and deliberately so. A *template* has no sending
    | context, which is why TemplateService does not run the resolvability
    | check when it stores a version either (docs/preparation/field-schema.md,
    | "Checks that need context"). With the list empty the editor skips the
    | check and says on screen that it skipped it — an omitted check is never
    | reported as a passed one. Validating against an empty list instead would
    | reject every prefill in the document.
    |
    | A deployment whose sending context does have a fixed variable set names
    | it here as a comma-separated list and gets the check back at draft time
    | rather than at send time.
    |
    */

    'preparation' => [
        'prefill_variables' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ESIGN_PREFILL_VARIABLES', ''))
        ))),

        /*
         * How far, in points, a `cross_check` anchor may resolve from the rectangle the
         * document declares before the disagreement is refused.
         *
         * Only `anchor.placement: "cross_check"` reads this: that mode is for a document whose
         * layout the consumer generated itself, where the coordinates are already known and the
         * anchor is there to prove they still describe the page. When the two disagree by more
         * than this, one of them is stale and there is no way to tell which, so neither is used
         * and the send is refused.
         *
         * One point (about a third of a millimetre) by default, deliberately tight: a generous
         * tolerance turns the check into a formality that passes on a page whose text has moved.
         * A document may name its own `anchor.tolerance`, which wins over this.
         * See docs/preparation/anchors.md.
         *
         * Left uncast on purpose. `(float) "one"` is `0.0`, which is a legal tolerance, so a
         * casting typo would silently switch every cross-check to demanding an exact match rather
         * than failing as the configuration mistake it is. The provider parses it.
         */
        'anchor_cross_check_tolerance' => env('ESIGN_ANCHOR_CROSS_CHECK_TOLERANCE', 1.0),
    ],

    /*
    |--------------------------------------------------------------------------
    | Whether the operator actually set the provider URL
    |--------------------------------------------------------------------------
    |
    | `bherila-auth.oauth_client.provider` carries a package default
    | (`bherila`), so it is never empty and cannot answer "did this operator
    | configure a provider?" on its own. `oauth_provider` mirrors the raw
    | variable so esign:bootstrap-owner can tell "unset" from "set to the
    | default's own value". `oauth_provider_url` has no such package default
    | to work around — `bherila-auth.oauth_client.base_url` reads the same
    | `OAUTH_PROVIDER_URL` variable with no fallback — but it is still read
    | through config rather than by calling env() at the call site, which
    | keeps the answer correct under `config:cache`, where env() returns null.
    |
    | Consumed by esign:bootstrap-owner, which must refuse to bind an SSO owner
    | to a provider nobody chose.
    |
    */

    'oauth_provider_url' => env('OAUTH_PROVIDER_URL', ''),

    'oauth_provider' => env('OAUTH_PROVIDER', ''),

    /*
    |--------------------------------------------------------------------------
    | Guest signing access and capture (Stage 3, issues #25 and #26)
    |--------------------------------------------------------------------------
    |
    | Recipients are not application users. They arrive holding one opaque
    | invitation credential, exchange it for a scoped session in an explicit
    | POST, and act only inside that session. Everything below is the
    | deployment's half of that arrangement; the rules themselves live in
    | App\Domain\Signing\Sessions and App\Domain\Signing\Capture, and the
    | flow is described in docs/signing/guest-access.md.
    |
    */

    'signing' => [

        // Hours after an invitation was sent before the first reminder. Measured
        // from `envelope_recipients.invited_at`.
        'reminder_after_hours' => (int) env('ESIGN_SIGNING_REMINDER_AFTER_HOURS', 72),

        // Minimum hours between two reminders to the same person.
        'reminder_interval_hours' => (int) env('ESIGN_SIGNING_REMINDER_INTERVAL_HOURS', 24),

        // Minimum minutes between a sender's "Resend invitation" and the previous
        // invitation or reminder to the same person. A button pressed twice must
        // not mail somebody twice; ten minutes is long enough for that and short
        // enough that a sender who has just fixed something is not kept waiting.
        'resend_cooldown_minutes' => (int) env('ESIGN_SIGNING_RESEND_COOLDOWN_MINUTES', 10),

        // How long an invitation credential stays usable, from the moment it is
        // issued. Seven days by default: long enough to survive a weekend and an
        // out-of-office, short enough that a forwarded mail from last quarter is
        // not a signing credential. Reissuing revokes the previous one.
        'invitation_ttl_hours' => (int) env('ESIGN_SIGNING_INVITATION_TTL_HOURS', 168),

        // A signing session's lifetime, refreshed on each authorized request
        // (a sliding window). Two hours is a long review of a long contract; it
        // is not an ambient login, and nothing renews it after the browser is
        // closed because the cookie is a session cookie.
        'session_ttl_minutes' => (int) env('ESIGN_SIGNING_SESSION_TTL_MINUTES', 120),

        // Deployment-wide default for mailbox OTP on top of the link. A
        // workspace may turn it on for everything it sends, and one envelope may
        // override both. Resolution is envelope, then workspace, then this.
        //
        // Off by default and honestly labelled: an emailed code demonstrates
        // continued access to the same mailbox the link went to. It is a second
        // check on the same factor, not a second factor, and it is never an
        // eIDAS advanced or qualified signature (docs/HANDOFF.md section 9).
        'require_otp' => filter_var(env('ESIGN_SIGNING_REQUIRE_OTP', false), FILTER_VALIDATE_BOOLEAN),

        // Deployment defaults for the signer's Decline and Finish later buttons
        // (issue #165). Resolution is envelope, then workspace, then these; a
        // template's values are copied onto envelopes built from it. With
        // allow_decline false the state machine also refuses a decline, so the
        // agreement can only be stopped by cancelling it.
        'allow_decline' => filter_var(env('ESIGN_SIGNING_ALLOW_DECLINE', true), FILTER_VALIDATE_BOOLEAN),
        'show_save_for_later' => filter_var(env('ESIGN_SIGNING_SHOW_SAVE_FOR_LATER', true), FILTER_VALIDATE_BOOLEAN),

        // Exact origins (https://app.example.com) a signing page may announce its
        // progress to with postMessage (issue #168, docs/signing/embedded-events.md).
        // Comma-separated. Empty — the default — posts nothing anywhere. This does
        // not make signing pages frameable; frame-ancestors stays 'none'.
        'embed_origins' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ESIGN_SIGNING_EMBED_ORIGINS', '')),
        ))),

        'otp' => [
            'length' => 6,
            'ttl_minutes' => (int) env('ESIGN_SIGNING_OTP_TTL_MINUTES', 10),

            // Wrong codes tolerated before the challenge is burned and a new one
            // has to be requested. Counted on the challenge, so guessing cannot
            // be spread across parallel requests.
            'max_attempts' => (int) env('ESIGN_SIGNING_OTP_MAX_ATTEMPTS', 5),

            // Issuance limits, applied per destination address and per client
            // address through Laravel's RateLimiter. The address limit stops a
            // mailbox being used as a bullhorn; the IP limit stops one client
            // enumerating recipients.
            'per_address_per_hour' => (int) env('ESIGN_SIGNING_OTP_PER_ADDRESS_PER_HOUR', 5),
            'per_ip_per_hour' => (int) env('ESIGN_SIGNING_OTP_PER_IP_PER_HOUR', 20),

            // Verification attempts accepted from one client address per hour,
            // independent of which challenge they are aimed at.
            'verify_per_ip_per_hour' => (int) env('ESIGN_SIGNING_OTP_VERIFY_PER_IP_PER_HOUR', 30),

            // "Send me a code" on a refused invitation link (re-verifying the
            // mailbox from a spent link, docs/signing/guest-access.md). Presses
            // per client address per hour, counted for every token alike; codes
            // per recipient per hour; and the shortest gap between two codes to
            // one recipient. Over any of them the page is the same and nothing
            // is mailed.
            'reverify_per_ip_per_hour' => (int) env('ESIGN_SIGNING_OTP_REVERIFY_PER_IP_PER_HOUR', 20),
            'reverify_per_recipient_per_hour' => (int) env('ESIGN_SIGNING_OTP_REVERIFY_PER_RECIPIENT_PER_HOUR', 3),
            'reverify_cooldown_seconds' => (int) env('ESIGN_SIGNING_OTP_REVERIFY_COOLDOWN_SECONDS', 60),
        ],

        // Attempts to exchange an invitation for a session, per client address
        // per hour. A link that is being brute-forced is not a link anybody has.
        'start_per_ip_per_hour' => (int) env('ESIGN_SIGNING_START_PER_IP_PER_HOUR', 30),

        // Fetches of the compatibility resolver's form, `GET /signing/{recipient}`, per client
        // address per hour. The form looks nothing up and is the same for every identifier, so
        // this bounds probing rather than hiding an answer (docs/security/review-2026-09.md
        // finding G-3). Generous: a recipient reopening the link, and a mail scanner fetching it
        // first, are both a handful of requests.
        'legacy_show_per_ip_per_hour' => (int) env('ESIGN_SIGNING_LEGACY_SHOW_PER_IP_PER_HOUR', 60),

        // Captured signature and initials images. A submitted image is decoded
        // with GD, measured, and re-encoded as a PNG before it is stored, so what
        // ends up on the agreement is bytes this application produced. SVG, HTML,
        // and remote URLs are refused outright rather than sanitized.
        'max_signature_image_bytes' => (int) env('ESIGN_SIGNING_MAX_SIGNATURE_IMAGE_BYTES', 204_800),
        'max_signature_image_width' => (int) env('ESIGN_SIGNING_MAX_SIGNATURE_IMAGE_WIDTH', 2_000),
        'max_signature_image_height' => (int) env('ESIGN_SIGNING_MAX_SIGNATURE_IMAGE_HEIGHT', 800),

        // Hosts a `?return=` destination may point at once signing finishes.
        // Comma-separated hostnames, compared exactly and case-insensitively
        // against the URL's host. Anything else is ignored — not rejected with an
        // error the caller can probe, and never reflected back into a redirect.
        // Empty means no return destination is ever honoured, which is the safe
        // default for a deployment that has not thought about it.
        'return_url_allowlist' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ESIGN_SIGNING_RETURN_URL_ALLOWLIST', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Finalization (Stage 3, issue #94)
    |--------------------------------------------------------------------------
    |
    | Finalization is started by the last acceptance
    | (App\Domain\Evidence\Finalization\FinalizationTrigger), which queues
    | FinalizeEnvelope after the transition commits. This key belongs to the
    | recovery pass behind it, `esign:finalization:resume`, scheduled every five
    | minutes in routes/console.php, and to the `finalization_backlog` readiness
    | probe, which counts exactly the set that command would re-dispatch.
    |
    | How long an envelope may sit in `finalizing` with no worker on it before
    | the sweep queues it again. It is a floor on the wait, not a timeout: a run
    | that started inside the window is a worker still sealing, and sealing a
    | large document with a timestamp round trip is legitimately slow. Ten
    | minutes is comfortably longer than any observed attempt and short enough
    | that a lost job costs a signer minutes rather than a day.
    |
    | Raising it delays recovery; lowering it below the slowest real sealing time
    | starts allocating competing generations, which is safe (the publishing
    | compare-and-swap lets exactly one attempt publish) but wasteful.
    |
    | max_abandoned_attempts (issue #299) bounds attempts that end without a
    | result: a worker that ran out of memory, was killed, or reached the job's
    | 600-second timeout throws nothing and leaves only an unfinished run. Once
    | this many attempts in a row have ended that way, and the newest is older
    | than both this window and the job timeout (so no worker can still hold
    | it), the sweep moves the envelope to `finalization_failed` through the
    | ordinary failure transition, with a reason starting `attempts_exhausted`,
    | instead of re-dispatching it again
    | (App\Domain\Evidence\Finalization\AbandonedAttempts). Attempts that end
    | normally, in success or failure, never count, and one in between starts
    | the count again.
    |
    | Three: one crash is routinely something else's fault (a deploy restarting
    | the worker, a neighbour taking the host's memory), and two in a row can
    | still be; a third identical death is the envelope, and each attempt costs
    | a whole worker's memory for up to ten minutes. With the default window the
    | sender is told within about half an hour, and the operator's retry starts
    | the count afresh. Minimum 1.
    |
    */

    'finalization' => [
        'resume_after_minutes' => (int) env('ESIGN_FINALIZATION_RESUME_AFTER_MINUTES', 10),

        'max_abandoned_attempts' => (int) env('ESIGN_FINALIZATION_MAX_ABANDONED_ATTEMPTS', 3),

        // Where an evidence export stages its members and builds its ZIP before the response
        // streams it, both removed afterwards (App\Domain\Evidence\Finalization\ExportStaging).
        // Unset, the system temporary directory. Set it to a private, local directory with room
        // for the largest export when /tmp is small or shared.
        'export_working_directory' => env('ESIGN_EXPORT_WORKING_DIRECTORY') ?: null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention, legal hold, and deletion (Stage 5, issue #40)
    |--------------------------------------------------------------------------
    |
    | Three policies, deliberately separate, because they protect different
    | things and an operator has to be able to set them independently
    | (docs/HANDOFF.md section 12). One combined "retention days" would mean
    | choosing between keeping authentication logs too long and deleting
    | executed agreements too soon. The runbook is docs/operations/retention.md.
    |
    | `esign:retention:run` reads all three. Nothing here deletes anything on
    | its own; a policy is only applied when that command runs, and a legal
    | hold overrides every one of them.
    |
    */

    'retention' => [

        /*
        | Authentication audit rows (`auth_audit_log`, owned by auth-laravel).
        |
        | 400 days rather than 365 so a year-on-year comparison and an annual
        | review still have the previous cycle to look at. These rows are
        | operational security history, not evidence about an agreement: no
        | attestation, digest, or artifact depends on one, which is why this is
        | the only policy with a finite default.
        */
        'auth_logs_days' => (int) env('ESIGN_RETENTION_AUTH_LOGS_DAYS', 400),

        /*
        | Drafts that were never sent, and uploaded documents that no envelope
        | and no template version references.
        |
        | Nobody signed anything, so there is nothing to retain and nothing to
        | prove; what is left is an uploaded PDF sitting on a private disk for
        | no reason. Ninety days is long enough that a sender who started a
        | draft before a quarter-end break still finds it.
        |
        | "Never sent" is `state = draft` with a null `sent_at`, not "no
        | recipient has signed". A cancelled or expired envelope went out to
        | somebody and is history rather than an abandoned draft.
        */
        'abandoned_drafts_days' => (int) env('ESIGN_RETENTION_ABANDONED_DRAFTS_DAYS', 90),

        /*
        | Executed agreements. Null means never delete automatically, and that
        | is the shipped default.
        |
        | docs/HANDOFF.md section 12: "Default to no automatic deletion of
        | executed documents until an operator has configured a reviewed
        | policy." A number here is a decision about how long this deployment
        | is required to be able to produce a signed agreement, and only the
        | operator knows what that requirement is — it comes from the
        | jurisdictions the agreements were signed under and from whatever
        | contractual retention the counterparties agreed to, neither of which
        | a default can guess. An unset value is therefore not an oversight to
        | be filled in with something plausible; it is the safe answer.
        |
        | Set ESIGN_RETENTION_EXECUTED_DOCUMENTS_DAYS to a positive integer to
        | turn the policy on. An empty string, `null`, `0`, or a negative value
        | all mean "not configured", so a half-finished .env edit cannot switch
        | deletion on by accident.
        */
        'executed_documents_days' => env('ESIGN_RETENTION_EXECUTED_DOCUMENTS_DAYS'),

        /*
        | How long a soft-deleted envelope keeps its bytes.
        |
        | `esign:retention:run` soft-deletes the envelope and records every
        | artifact digest it is scheduled to destroy;
        | `esign:retention:purge-blobs` removes the objects, and only for rows
        | that have been soft-deleted for longer than this. The gap is the
        | window in which a retention decision made in error is still one
        | UPDATE away from being undone, which is the difference between a
        | policy and an accident.
        */
        'purge_grace_days' => (int) env('ESIGN_RETENTION_PURGE_GRACE_DAYS', 30),

        /*
        | Age, in days, at which the `artifact_integrity` readiness probe stops
        | trusting the last `esign:artifacts:verify` run. Eight, because
        | routes/console.php runs the verification weekly: seven would warn on
        | every ordinary schedule drift, and anything much larger would let a
        | verification that stopped running go unnoticed for a fortnight.
        */
        'verification_warn_days' => (int) env('ESIGN_RETENTION_VERIFICATION_WARN_DAYS', 8),

        /*
        | Where `esign:backup:manifest` writes when `--path` is not given, and
        | where `esign:restore:verify` looks when `--manifest` is not given.
        | Relative paths resolve against the application base path.
        */
        'manifest_path' => env('ESIGN_BACKUP_MANIFEST_PATH', 'storage/app/backups/manifest.json'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Branding
    |--------------------------------------------------------------------------
    |
    | The deployment's own presentation, and the default every workspace starts
    | from. The product name is APP_NAME. A workspace owner or administrator can
    | override the name recipients see, a logo, the mail From name and Reply-To,
    | and a support line on the workspace's Settings page
    | (App\Domain\Identity\Branding\BrandResolver resolves the two).
    |
    | support_text is plain text shown to recipients on signing pages, in mail,
    | and on the completion report: who to contact about an agreement. Empty
    | shows nothing.
    |
    | Branding never changes what is sealed or by whom: the executed PDF is sealed
    | under the service's own certificate whatever the brand says.
    |
    */

    'branding' => [
        'support_text' => (string) env('ESIGN_BRANDING_SUPPORT_TEXT', ''),

        // Uploaded workspace logos. PNG and JPEG only: SVG can carry script and
        // most mail clients will not render it. Small on purpose, since every
        // signing page and message carries it.
        'logo_max_bytes' => 524_288,
        'logo_max_width' => 2000,
        'logo_max_height' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Contracts: terms and derived status (docs/contracts/README.md)
    |--------------------------------------------------------------------------
    |
    | Terms are calendar dates (an effective date, a term end, a termination
    | date), not instants, so "today" has to be a calendar date too. It is the
    | date in `timezone` — one zone for the whole deployment, never the
    | viewer's or a counterparty's. UTC by default: a contract that ends on
    | 31 December ends when that date is over in this zone, and the daily
    | refresh runs just after midnight here.
    |
    | `expiring_lead_days` is how far ahead a contract reads `expiring`: that
    | many days before a term end that will not renew, a termination's
    | effective date, or the notice deadline of a term that will renew.
    |
    | `unused_upload_grace_days` is how long an upload-first import upload that
    | was never used is kept after it expired (24 hours after it was requested)
    | before `esign:contracts:prune-uploads` removes it and, unless an imported
    | document or a waiting upload names the same bytes, its file.
    |
    */

    'contracts' => [
        'timezone' => (string) env('ESIGN_CONTRACTS_TIMEZONE', 'UTC'),
        'expiring_lead_days' => (int) env('ESIGN_CONTRACTS_EXPIRING_LEAD_DAYS', 30),
        'unused_upload_grace_days' => (int) env('ESIGN_CONTRACTS_UNUSED_UPLOAD_GRACE_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | Restore drill (Stage 5, issue #40)
    |--------------------------------------------------------------------------
    |
    | Set ESIGN_RESTORE_DRILL=1 in the throwaway environment a backup is
    | restored into. It does two things, and both matter:
    |
    |  - `esign:restore:verify` refuses to run without it, so the drill cannot
    |    be pointed at a live instance by a mistyped host.
    |  - Outbound mail and webhook delivery refuse to send. A restored database
    |    holds real recipient addresses and real endpoint URLs with queued work
    |    against both; a worker started in that copy would re-invite people to
    |    agreements they already signed and re-POST completion events to a
    |    production consumer. Nothing about the copy tells it that it is a copy,
    |    so this variable does.
    |
    | It is a refusal rather than a redirect to a log mailer: a suppressed send
    | that looks like a successful one teaches the drill nothing.
    |
    */

    'restore_drill' => filter_var(
        env('ESIGN_RESTORE_DRILL', false),
        FILTER_VALIDATE_BOOLEAN
    ),

];
