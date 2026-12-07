# shellcheck shell=bash
#
# The end-to-end scenario both deployment profiles run (issue #37). Sourced, never executed:
# scripts/e2e/compose-smoke.sh (Docker) and scripts/e2e/cpanel-smoke.sh (cPanel release bundle)
# each bring their profile up, define the hooks below, and call `e2e_run`. One copy of the
# scenario, so the two profiles cannot drift into proving different things.
#
#   1. An owner, a workspace and a Firma-compatible API credential, created with the operator
#      commands a real install uses.
#   2. scripts/e2e/drive.py creates and sends a signing request through the facade, follows the
#      invitation the queue worker scheduled and sent, and signs as the guest over HTTPS — CSRF,
#      cookies and all.
#   3. With the queue worker stopped, the signature leaves the envelope `finalizing`. A held row
#      lock on the envelope freezes the restarted worker inside the finalization job; the worker
#      is then killed with SIGKILL. The profile's own recovery must complete it exactly once.
#   4. The sealed PDF downloaded through the facade must hash to the published artifact's digest,
#      and `esign:artifacts:verify` must re-read every artifact and validate its seal.
#   5. The owner connects an MCP client with OAuth (issues #242, #243): discovery from the
#      endpoint's challenge, self-registration, sign-in and consent for the workspace, the PKCE
#      exchange, and calls with the issued token. Proves the profile's Passport keys sign and
#      verify tokens. The agent lists contracts, drafts from a template the owner published, asks
#      to send (the owner declines the request on the agreement, and the agent reads why) until
#      the owner allows their own agents to send, then sends; the
#      owner disconnects it on the Connected agents page and its token and refresh are refused.
#      The audit trail must name the owner, the client and `via: mcp` for the draft and the send,
#      and record the permission change and the disconnect.
#
# Hooks the profile defines before calling e2e_run:
#
#   BASE                 HTTPS origin of the profile's TLS front end (also its APP_URL)
#   CA                   PEM file that front end's certificate chains to; nothing else is trusted
#   sql QUERY            print the result of one query against the application database, as root
#   sql_session SQL      run statements in one root session (backgrounded to hold a lock)
#   artisan ARGS...      `php artisan` where the web role runs
#   profile_ready        optional: checks once identities exist and before anything is sent
#   worker_stop          stop working the queue, and return once no worker is running
#   worker_start         start working the queue again
#   worker_kill          SIGKILL whatever is working the queue, while it is inside the job
#   worker_recover       what the profile does after the kill; the scenario then waits for the
#                        envelope to complete for E2E_COMPLETION_TIMEOUT seconds (default 90)
#   verify_artifacts     `esign:artifacts:verify` where the artifacts can be read
#
# Sets, for the profile to use afterwards: API_KEY, ENVELOPE, DIGEST.

E2E_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
E2E_DRIVE="${E2E_DIR}/drive.py"
E2E_PDF="${E2E_DIR}/../../tests/Fixtures/pdf/single-page-letter.pdf"
E2E_SIGNER=signer@e2e.example.test
E2E_OWNER=owner@e2e.example.test
E2E_OWNER_PASSWORD=synthetic-e2e-password

log() { printf '\n==> %s\n' "$*"; }
die() { echo "$*" >&2; exit 1; }

drive() { python3 "$E2E_DRIVE" "$1" --base "$BASE" --ca "$CA" "${@:2}"; }

envelope_state() { sql "SELECT state FROM envelopes WHERE public_id='${ENVELOPE}'"; }

envelope_artifacts() {
    sql "SELECT COUNT(*) FROM artifacts a JOIN envelopes e ON e.id = a.envelope_id WHERE e.public_id='${ENVELOPE}'${1:+ AND a.kind='$1'}"
}

e2e_identities() {
    artisan esign:create-user --name='E2E Owner' --email="$E2E_OWNER" --password="$E2E_OWNER_PASSWORD" >/dev/null
    artisan esign:bootstrap-owner --user="$E2E_OWNER" --workspace=e2e --name='E2E Workspace' >/dev/null
    API_KEY=$(artisan esign:credential:issue --workspace=e2e --label='end-to-end smoke' \
        --scope=compat:firma-v1 --scope=envelopes:read --scope=envelopes:write \
        | grep -oE 'esk_[A-Za-z0-9]+_[A-Za-z0-9]+' | head -1)
    [ -n "$API_KEY" ] || die "No credential was issued"
}

e2e_send() {
    log "Creating and sending through the facade"
    ENVELOPE=$(drive send --key "$API_KEY" --pdf "$E2E_PDF" --email "$E2E_SIGNER")
    echo "envelope ${ENVELOPE}"

    # The worker schedules the invitation and sends it. Its URL is read from the queued message,
    # as a mail client reads it from the message it receives.
    local i state
    INVITATION=""
    for i in $(seq 1 90); do
        INVITATION=$(sql "SELECT JSON_UNQUOTE(JSON_EXTRACT(context, '\$.action_url')) FROM outbound_mails WHERE kind='invitation' AND to_email='${E2E_SIGNER}' ORDER BY id DESC LIMIT 1")
        state=$(sql "SELECT state FROM outbound_mails WHERE kind='invitation' AND to_email='${E2E_SIGNER}' ORDER BY id DESC LIMIT 1")
        [ -n "$INVITATION" ] && [ "$INVITATION" != NULL ] && [ "$state" = sent_to_provider ] && break
        sleep 1
    done
    [ -n "$INVITATION" ] && [ "$INVITATION" != NULL ] || die "No invitation was queued"
    # Sent, not just queued: an SMTP server inside the profile accepted it.
    [ "$state" = sent_to_provider ] || die "The invitation was queued but never sent (state '${state}')"
    echo "invitation sent after ${i}s"
}

e2e_sign() {
    # Stopped before the signature, so the finalization the signature queues waits for e2e_interrupt.
    worker_stop

    log "Signing as the guest, over HTTPS"
    drive sign --url "$INVITATION"

    local state
    state=$(envelope_state)
    [ "$state" = finalizing ] || die "Expected finalizing after the last signature, got '${state}'"
    [ "$(envelope_artifacts)" = 0 ] || die "An artifact exists before the worker ran"
}

e2e_interrupt() {
    log "Holding the envelope lock and starting the worker"
    sql_session "BEGIN; SELECT id FROM envelopes WHERE public_id='${ENVELOPE}' FOR UPDATE; SELECT SLEEP(40); COMMIT;" >/dev/null 2>&1 &
    local holder=$! blocked="" waits reserved state
    sleep 2
    worker_start

    for _ in $(seq 1 60); do
        waits=$(sql "SELECT COUNT(*) FROM performance_schema.data_lock_waits")
        reserved=$(sql "SELECT COUNT(*) FROM jobs WHERE reserved_at IS NOT NULL AND payload LIKE '%FinalizeEnvelope%'")
        if [ "${waits:-0}" -gt 0 ] && [ "${reserved:-0}" -gt 0 ]; then blocked=1; break; fi
        sleep 0.5
    done
    [ -n "$blocked" ] || die "The worker never blocked inside the finalization job"

    log "Killing the worker with SIGKILL while it is inside the job"
    worker_kill
    wait "$holder" || true

    state=$(envelope_state)
    [ "$state" = finalizing ] || die "Expected the envelope still finalizing after the kill, got '${state}'"
    [ "$(envelope_artifacts)" = 0 ] || die "The killed attempt published an artifact"
}

e2e_await_completion() {
    local timeout="${E2E_COMPLETION_TIMEOUT:-90}" finished="" i executed
    for i in $(seq 1 "$timeout"); do
        [ "$(envelope_state)" = completed ] && { finished=1; break; }
        sleep 1
    done
    [ -n "$finished" ] || die "The envelope never completed after recovery (state '$(envelope_state)')"
    echo "completed ${i}s after recovery began"

    executed=$(envelope_artifacts executed_pdf)
    [ "$executed" = 1 ] || die "Expected exactly one executed PDF, found ${executed}"
}

e2e_download() {
    log "Downloading and verifying the sealed PDF"
    DIGEST=$(sql "SELECT a.sha256 FROM artifacts a JOIN envelopes e ON e.id = a.envelope_id WHERE e.public_id='${ENVELOPE}' AND a.kind='executed_pdf'")
    [ -n "$DIGEST" ] || die "No executed PDF digest was recorded"
    drive download --key "$API_KEY" --envelope "$ENVELOPE" --sha256 "$DIGEST"
}

e2e_oauth() {
    log "Connecting an MCP client as the owner, with OAuth"
    local out client envelope count
    out=$(drive oauth --email "$E2E_OWNER" --password "$E2E_OWNER_PASSWORD" --workspace e2e \
        --template-pdf "${E2E_DIR}/../../tests/Fixtures/pdf/nda-two-signers.pdf" \
        --template-schema "${E2E_DIR}/../../tests/Fixtures/schema/nda-two-signers.json") \
        || die "The OAuth walk-through failed"
    read -r client envelope <<<"$out"
    [ -n "$client" ] && [ -n "$envelope" ] || die "The OAuth walk-through printed no client and envelope"

    log "Checking the agent's audit trail"
    [ "$(sql "SELECT state FROM envelopes WHERE public_id='${envelope}'")" = sent ] \
        || die "The agent's envelope is not sent"
    count=$(sql "SELECT COUNT(*) FROM esign_audit_events WHERE action IN ('integration.native.envelope_created', 'integration.native.envelope_sent') AND actor_type='user' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.via'))='mcp' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.oauth_client.id'))='${client}'")
    [ "$count" = 2 ] || die "Expected the draft and the send audited as the owner via MCP, found ${count}"
    count=$(sql "SELECT COUNT(*) FROM esign_audit_events WHERE action='agents.send_request_created' AND actor_type='user' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.via'))='mcp' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.requested_via'))='mcp'")
    [ "$count" = 1 ] || die "Expected the agent's send request audited as the owner via MCP, found ${count}"
    count=$(sql "SELECT COUNT(*) FROM esign_audit_events WHERE action='agents.send_request_declined' AND actor_type='user' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.reason'))='E2E: not yet'")
    [ "$count" = 1 ] || die "Expected the declined send request audited with its reason, found ${count}"
    count=$(sql "SELECT COUNT(*) FROM esign_audit_events WHERE action='identity.member_agent_permissions_changed' AND actor_type='user' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.to.send_ceiling'))='true'")
    [ "$count" = 1 ] || die "Expected one audited change allowing the owner's agents to send, found ${count}"
    count=$(sql "SELECT COUNT(*) FROM esign_audit_events WHERE action='identity.agent_connection_disconnected' AND actor_type='user' AND JSON_UNQUOTE(JSON_EXTRACT(payload, '\$.oauth_client.id'))='${client}'")
    [ "$count" = 1 ] || die "Expected the disconnect audited, found ${count}"
    echo "audited: draft, send request and send via MCP as the owner, the decline, the permission change, the disconnect"
}

e2e_run() {
    log "Creating the owner, workspace and API credential"
    e2e_identities
    if declare -F profile_ready >/dev/null; then profile_ready; fi

    e2e_send
    e2e_sign
    e2e_interrupt

    log "Recovering"
    worker_recover
    e2e_await_completion

    e2e_download
    log "Re-reading and re-validating every artifact"
    verify_artifacts

    e2e_oauth
}
