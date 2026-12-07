#!/usr/bin/env python3
"""HTTP driver for the end-to-end smoke tests (issue #37). See scripts/e2e/scenario.sh.

Plays the two outside parties the stack serves, over real HTTP and nothing else:

* the consumer, through the Firma-compatible facade with its API key (`send`, `download`);
* the guest signer, through the signing pages as a browser does (`sign`): landing GET, Continue
  POST, values POST, accept POST, carrying the session cookies and the CSRF token forward;
* a person connecting a chat client to the MCP endpoint with OAuth (`oauth`, issues #242 and
  #243): the client's discovery and registration, the person's sign-in and consent in the browser,
  the PKCE code exchange, and the client's calls with the token it was issued: listing contracts,
  preparing a draft from a template the person published, and sending it once the person has let
  agents send. The person then disconnects the client on the Connected agents page and the token
  and its refresh are refused. Prints `<client id> <envelope id>` for the scenario's audit checks.

Standard library only. The stack is reached over HTTPS through its TLS front end, trusting that
front end's own root (`--ca`) and nothing else. Cookies are kept by hand, so every `Set-Cookie`
on a redirect hop is carried forward exactly as a browser would.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import secrets
import html
import ssl
import json
import re
import struct
import sys
import urllib.error
import urllib.parse
import urllib.request
import zlib

FACADE = "/functions/v1/signing-request-api"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):  # noqa: D401 - urllib hook
        return None


OPENER = urllib.request.build_opener(NoRedirect, urllib.request.ProxyHandler({}))


def trust(cafile: str) -> None:
    """Trust the stack's own TLS root, and only it: no system store, verification on."""
    global OPENER
    context = ssl.create_default_context(cafile=cafile)
    OPENER = urllib.request.build_opener(
        NoRedirect, urllib.request.ProxyHandler({}), urllib.request.HTTPSHandler(context=context),
    )


class Browser:
    def __init__(self, base: str) -> None:
        self.base = base.rstrip("/")
        self.cookies: dict[str, str] = {}

    def request(self, method: str, url: str, body: bytes | None = None, headers: dict[str, str] | None = None):
        target = url if url.startswith("http") else self.base + url
        req = urllib.request.Request(target, data=body, method=method, headers=dict(headers or {}))
        if self.cookies:
            req.add_header("Cookie", "; ".join(f"{k}={v}" for k, v in self.cookies.items()))
        try:
            response = OPENER.open(req, timeout=60)
        except urllib.error.HTTPError as error:  # 3xx/4xx/5xx all arrive here without redirects
            response = error
        for header in response.headers.get_all("Set-Cookie") or []:
            name, _, rest = header.partition("=")
            self.cookies[name.strip()] = rest.split(";", 1)[0]
        return response.status, dict(response.headers), response.read()

    def follow(self, method: str, url: str, body: bytes | None = None, headers: dict[str, str] | None = None):
        status, head, payload = self.request(method, url, body, headers)
        hops = 0
        while status in (301, 302, 303, 307, 308) and hops < 5:
            url = head.get("Location") or head.get("location")
            status, head, payload = self.request("GET", url)
            hops += 1
        return status, head, payload


def fail(message: str, payload: bytes | None = None) -> None:
    print("drive.py: " + message, file=sys.stderr)
    if payload:
        print(payload[:2000].decode("utf-8", "replace"), file=sys.stderr)
    sys.exit(1)


def png_data_url(width: int = 300, height: int = 100) -> str:
    """A transparent PNG with one dark horizontal stroke: a synthetic drawn signature."""
    rows = b""
    for y in range(height):
        pixel = b"\x11\x11\x11\xff" if y == height // 2 else b"\x00\x00\x00\x00"
        rows += b"\x00" + pixel * width

    def chunk(kind: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data) & 0xFFFFFFFF)

    png = b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", width, height, 8, 6, 0, 0, 0))
    png += chunk(b"IDAT", zlib.compress(rows)) + chunk(b"IEND", b"")
    return "data:image/png;base64," + base64.b64encode(png).decode()


def api(base: str, key: str, method: str, path: str, body: dict | None = None):
    browser = Browser(base)
    data = None if body is None else json.dumps(body).encode()
    headers = {"Authorization": key, "Accept": "application/json"}
    if data is not None:
        headers["Content-Type"] = "application/json"
    return browser.request(method, FACADE + path, data, headers)


def send(args) -> None:
    with open(args.pdf, "rb") as handle:
        document = base64.b64encode(handle.read()).decode()

    status, _, payload = api(args.base, args.key, "POST", "/signing-requests/create-and-send", {
        "name": "Synthetic end-to-end agreement",
        "document": document,
        "recipients": [{
            "first_name": "Dana", "last_name": "Signer", "email": args.email,
            "designation": "Signer", "order": 1,
        }],
        "fields": [{
            "type": "signature", "page_number": 1, "variable_name": "Signer Signature",
            "position": {"x": 10.0, "y": 70.0, "width": 30.0, "height": 5.0},
        }],
    })
    if status != 201:
        fail(f"create-and-send answered {status}", payload)
    print(json.loads(payload)["id"])


def sign(args) -> None:
    browser = Browser(args.base)
    landing = urllib.parse.urlparse(args.url).path

    status, _, page = browser.follow("GET", landing)
    if status != 200:
        fail(f"the invitation landing page answered {status}", page)
    text = page.decode("utf-8", "replace")
    action = re.search(r'<form[^>]+action="([^"]*?/start)"', text)
    if not action:
        fail("the landing page has no Continue form", page)
    if 'name="code"' in text:
        fail("the landing page asks for a mailbox code; this job signs without one", page)
    # Every hidden input of the form, the CSRF token among them, as a browser submits them.
    hidden = {
        html.unescape(name): html.unescape(value)
        for name, value in re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', text)
    }
    if "_token" not in hidden:
        fail("the landing form carries no CSRF token", page)

    status, head, page = browser.request(
        "POST", html.unescape(action.group(1)),
        urllib.parse.urlencode(hidden).encode(),
        {"Content-Type": "application/x-www-form-urlencoded"},
    )
    if status not in (302, 303):
        fail(f"Continue answered {status}", page)

    status, _, page = browser.follow("GET", head.get("Location") or head.get("location"))
    if status != 200:
        fail(f"the signing session page answered {status}", page)
    found = re.search(r'data-signing="([^"]+)"', page.decode("utf-8", "replace"))
    if not found:
        fail("the signing page carries no payload", page)
    payload = json.loads(html.unescape(found.group(1)))

    signatures = payload["required_signature_field_ids"]
    values = {field_id: png_data_url() for field_id in signatures}
    csrf = payload["csrf_token"]

    # A save quotes the review the page displayed; the server refuses it if the terms moved since.
    displayed = payload["reviewed"]
    status, _, saved = browser.request(
        "POST", payload["urls"]["values"], json.dumps({
            "values": values,
            "reviewed_material_sha256": displayed["material_values_sha256"],
            "reviewed_envelope_version": displayed["envelope_version"],
        }).encode(),
        {"Content-Type": "application/json", "Accept": "application/json", "X-CSRF-TOKEN": csrf,
         "X-Requested-With": "XMLHttpRequest"},
    )
    if status != 200:
        fail(f"saving the values answered {status}", saved)
    reviewed = json.loads(saved)["reviewed"]

    form = [
        ("_token", csrf), ("consent_accepted", "1"), ("intent_confirmed", "1"),
        ("consent_version", payload["consent"]["recorded_version"]),
        ("reviewed_material_sha256", reviewed["material_values_sha256"]),
        ("reviewed_envelope_version", str(reviewed["envelope_version"])),
    ] + [("signature_field_ids[]", field_id) for field_id in signatures]

    status, _, page = browser.request(
        "POST", payload["urls"]["accept"], urllib.parse.urlencode(form).encode(),
        {"Content-Type": "application/x-www-form-urlencoded"},
    )
    if status not in (302, 303):
        fail(f"accepting answered {status}", page)


def download(args) -> None:
    status, _, body = api(args.base, args.key, "GET", f"/signing-requests/{args.envelope}/download")
    if status != 200:
        fail(f"/download answered {status}", body)
    described = json.loads(body)
    if described.get("status") != "finished" or described.get("is_partial") is not False:
        fail("the download is not the finished agreement", body)

    # The link is a capability: no API key, as a browser follows it.
    status, _, pdf = Browser(args.base).request("GET", described["download_url"])
    if status != 200 or not pdf.startswith(b"%PDF-"):
        fail(f"the download link answered {status} without a PDF", pdf)
    digest = hashlib.sha256(pdf).hexdigest()
    if digest != args.sha256:
        fail(f"the downloaded PDF hashes to {digest}, and the published artifact to {args.sha256}")
    print(f"sealed PDF: {len(pdf)} bytes, sha256 {digest}")


def header(head: dict[str, str], name: str) -> str:
    """One response header, whatever case the server or the proxy gave its name."""
    for key, value in head.items():
        if key.lower() == name.lower():
            return value
    return ""


def json_call(browser: Browser, method: str, url: str, body: dict | None = None, headers: dict[str, str] | None = None):
    data = None if body is None else json.dumps(body).encode()
    sent = {"Accept": "application/json", **(headers or {})}
    if data is not None:
        sent["Content-Type"] = "application/json"
    status, head, payload = browser.request(method, url, data, sent)
    try:
        decoded = json.loads(payload) if payload else None
    except ValueError:
        decoded = None
    return status, head, decoded, payload


def multipart(field: str, filename: str, content: bytes, content_type: str) -> tuple[bytes, str]:
    """One file as multipart/form-data, as a browser's upload sends it."""
    boundary = "e2e-" + secrets.token_hex(12)
    body = (
        f"--{boundary}\r\nContent-Disposition: form-data; name=\"{field}\"; filename=\"{filename}\"\r\n"
        f"Content-Type: {content_type}\r\n\r\n"
    ).encode() + content + f"\r\n--{boundary}--\r\n".encode()
    return body, f"multipart/form-data; boundary={boundary}"


def console(person: Browser, method: str, url: str, body: dict | None = None, raw: tuple[bytes, str] | None = None):
    """A signed-in console request, carrying the CSRF token the last response set."""
    headers = {"Accept": "application/json", "X-XSRF-TOKEN": urllib.parse.unquote(person.cookies.get("XSRF-TOKEN", ""))}
    if raw is not None:
        data, headers["Content-Type"] = raw
    elif body is not None:
        data, headers["Content-Type"] = json.dumps(body).encode(), "application/json"
    else:
        data = None
    status, _, payload = person.request(method, url, data, headers)
    try:
        decoded = json.loads(payload) if payload else None
    except ValueError:
        decoded = None
    return status, decoded, payload


def oauth(args) -> None:
    """Connect an MCP client as a person, from nothing but the endpoint's URL."""
    client = Browser(args.base)
    person = Browser(args.base)
    origin = args.base.rstrip("/")
    redirect_uri = "http://127.0.0.1:3210/callback"
    mcp_headers = {"Accept": "application/json, text/event-stream", "Mcp-Protocol-Version": "2025-06-18"}
    initialize = {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {
        "protocolVersion": "2025-06-18", "capabilities": {},
        "clientInfo": {"name": "esign-e2e", "version": "1.0.0"},
    }}

    # 1. Discovery, as a client does it: the endpoint's challenge, then the two metadata documents.
    status, head, _, payload = json_call(client, "POST", "/api/v1/mcp", initialize, mcp_headers)
    challenge = header(head, "WWW-Authenticate")
    found = re.search(r'resource_metadata="([^"]+)"', challenge)
    if status != 401 or not found:
        fail(f"the MCP endpoint answered {status} without a resource_metadata challenge ({challenge!r})", payload)
    status, _, resource, payload = json_call(client, "GET", found.group(1))
    if status != 200 or resource.get("resource") != origin + "/api/v1/mcp":
        fail(f"the protected resource metadata answered {status} for another resource", payload)
    issuer = resource["authorization_servers"][0]
    status, _, server, payload = json_call(client, "GET", origin + "/.well-known/oauth-authorization-server")
    if status != 200 or server.get("issuer") != issuer or "S256" not in server.get("code_challenge_methods_supported", []):
        fail("the authorization server metadata does not match the resource's", payload)

    # 2. The client registers itself: public, no secret.
    scope = "mcp:use envelopes:read envelopes:write templates:read contracts:read"
    status, _, registered, payload = json_call(client, "POST", server["registration_endpoint"], {
        "client_name": "End-to-end agent", "redirect_uris": [redirect_uri],
        "grant_types": ["authorization_code", "refresh_token"], "response_types": ["code"],
        "token_endpoint_auth_method": "none", "scope": scope,
    })
    if status != 201 or "client_secret" in registered:
        fail(f"registration answered {status}", payload)
    client_id = registered["client_id"]

    # 3. The person signs in, in the browser the client opened.
    status, _, page = person.request("GET", "/login")
    if status != 200 or "XSRF-TOKEN" not in person.cookies:
        fail(f"the sign-in page answered {status} without a CSRF cookie", page)
    status, head, page = person.request("POST", "/login", urllib.parse.urlencode({
        "email": args.email, "password": args.password,
    }).encode(), {
        "Content-Type": "application/x-www-form-urlencoded",
        "X-XSRF-TOKEN": urllib.parse.unquote(person.cookies["XSRF-TOKEN"]),
    })
    if status not in (302, 303) or "/login" in header(head, "Location"):
        fail(f"signing in answered {status} to {header(head, 'Location')!r}", page)

    # 4. Consent: the client, what it asks for, and the person's workspace.
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).decode().rstrip("=")
    status, _, page = person.request("GET", server["authorization_endpoint"] + "?" + urllib.parse.urlencode({
        "response_type": "code", "client_id": client_id, "redirect_uri": redirect_uri, "scope": scope,
        "state": "e2e-state", "code_challenge": challenge, "code_challenge_method": "S256",
    }))
    text = page.decode("utf-8", "replace")
    if status != 200 or 'name="workspace"' not in text:
        fail(f"the consent screen answered {status} without a workspace choice", page)
    approve = re.search(r'<form[^>]*id="approve-authorization"[^>]*>(.*?)</form>', text, re.S)
    if not approve:
        fail("the consent screen has no approve form", page)
    form = {
        html.unescape(name): html.unescape(value)
        for name, value in re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', approve.group(1))
    }
    workspaces = re.findall(r'<input[^>]*name="workspace"[^>]*value="([^"]+)"', approve.group(1))
    if len(workspaces) != 1 or "auth_token" not in form:
        fail(f"expected exactly one workspace to choose, found {len(workspaces)}", page)
    form["workspace"] = html.unescape(workspaces[0])
    status, head, page = person.request("POST", server["authorization_endpoint"], urllib.parse.urlencode(form).encode(), {
        "Content-Type": "application/x-www-form-urlencoded",
    })
    location = header(head, "Location")
    query = urllib.parse.parse_qs(urllib.parse.urlparse(location).query)
    if status not in (302, 303) or not location.startswith(redirect_uri) or "code" not in query:
        fail(f"approving answered {status} to {location!r}", page)

    # 5. The code for tokens. No `resource`: the endpoint the client was pointed at is assumed.
    token_form = {"grant_type": "authorization_code", "client_id": client_id, "redirect_uri": redirect_uri,
                  "code": query["code"][0], "code_verifier": verifier}
    status, _, page = client.request("POST", server["token_endpoint"], urllib.parse.urlencode(token_form).encode(), {
        "Content-Type": "application/x-www-form-urlencoded", "Accept": "application/json",
    })
    if status != 200:
        fail(f"the code exchange answered {status}", page)
    tokens = json.loads(page)
    bearer = {"Authorization": "Bearer " + tokens["access_token"]}

    # 6. The client's calls: the MCP endpoint answers as the person, in their workspace.
    status, _, body, payload = json_call(client, "POST", "/api/v1/mcp", initialize, {**mcp_headers, **bearer})
    if status != 200 or "result" not in (body or {}):
        fail(f"initialize with the access token answered {status}", payload)
    status, _, body, payload = json_call(client, "POST", "/api/v1/mcp", {
        "jsonrpc": "2.0", "id": 2, "method": "tools/call", "params": {"name": "whoami", "arguments": {}},
    }, {**mcp_headers, **bearer})
    whoami = ((body or {}).get("result") or {}).get("structuredContent") or {}
    if status != 200 or whoami.get("workspace", {}).get("slug") != args.workspace or whoami.get("role") != "owner":
        fail(f"whoami answered {status} for another workspace or role", payload)

    # 7. The token is for the MCP endpoint only, and refreshes.
    status, _, _, payload = json_call(client, "GET", "/api/v1/me", headers=bearer)
    if status != 401:
        fail(f"the REST API accepted a token issued for the MCP endpoint ({status})", payload)
    status, _, page = client.request("POST", server["token_endpoint"], urllib.parse.urlencode({
        "grant_type": "refresh_token", "client_id": client_id, "refresh_token": tokens["refresh_token"],
    }).encode(), {"Content-Type": "application/x-www-form-urlencoded", "Accept": "application/json"})
    if status != 200:
        fail(f"refreshing answered {status}", page)
    tokens = json.loads(page)
    bearer = {"Authorization": "Bearer " + tokens["access_token"]}
    workspace = whoami["workspace"]["id"]
    print(f"OAuth: connected client {client_id} to workspace {args.workspace} as its owner", file=sys.stderr)

    calls = iter(range(10, 100))

    def tool(name: str, arguments: dict) -> tuple[int, dict, bytes]:
        status, _, body, payload = json_call(client, "POST", "/api/v1/mcp", {
            "jsonrpc": "2.0", "id": next(calls), "method": "tools/call",
            "params": {"name": name, "arguments": arguments},
        }, {**mcp_headers, **bearer})
        return status, (body or {}).get("result") or {}, payload

    # 8. Reads: the workspace's contracts, which include the agreement signed above.
    status, result, payload = tool("list_contracts", {})
    contracts = (result.get("structuredContent") or {}).get("data")
    if status != 200 or result.get("isError") or not isinstance(contracts, list) or not contracts:
        fail(f"list_contracts answered {status} without the signed agreement's contract", payload)

    # 9. The person publishes a template in the console, as they would before asking an agent.
    with open(args.template_pdf, "rb") as handle:
        upload = multipart("file", "e2e-nda.pdf", handle.read(), "application/pdf")
    with open(args.template_schema, encoding="utf-8") as handle:
        schema = json.load(handle)
    status, document, payload = console(person, "POST", f"/workspaces/{workspace}/documents", raw=upload)
    if status != 201:
        fail(f"uploading the template's document answered {status}", payload)
    status, template, payload = console(person, "POST", f"/workspaces/{workspace}/templates", {"name": "E2E agent NDA"})
    if status != 201:
        fail(f"creating the template answered {status}", payload)
    status, version, payload = console(person, "POST", f"/workspaces/{workspace}/templates/{template['id']}/versions", {
        "document_id": document["id"], "field_schema": schema,
    })
    if status != 201:
        fail(f"creating the template version answered {status}", payload)
    status, _, payload = console(person, "POST", f"/workspaces/{workspace}/templates/{template['id']}/versions/{version['version']}/publish")
    if status != 200:
        fail(f"publishing the template version answered {status}", payload)

    # 10. The agent prepares a draft from it.
    status, result, payload = tool("create_draft_from_template", {
        "template_version_id": version["id"],
        "title": "E2E agent draft",
        "recipients": [
            {"id": "buyer", "name": "E2E Buyer", "email": "buyer@e2e.example.test"},
            {"id": "counterparty", "name": "E2E Counterparty", "email": "counterparty@e2e.example.test"},
        ],
        "values": {"buyer_printed_name": "E2E Buyer", "agreement_effective_date": "2026-07-01"},
        "idempotency_key": "e2e-agent-draft",
    })
    draft = result.get("structuredContent") or {}
    if status != 200 or result.get("isError") or draft.get("state") != "draft":
        fail(f"create_draft_from_template answered {status}", payload)

    # 11. Sending waits for the person's agent permissions. Until they allow it, the agent asks:
    #     a send request the person sees on the agreement, with what would be sent, and declines
    #     with a reason the agent reads. Then they allow it on the members page (the person is an
    #     owner, so they raise their own ceiling), and the agent sends.
    status, result, payload = tool("send_envelope", {"envelope": draft["id"], "idempotency_key": "e2e-agent-ask"})
    asked = result.get("structuredContent") or {}
    if status != 200 or result.get("isError") or asked.get("approval") != "pending" or asked.get("state") != "draft":
        fail(f"send_envelope did not ask before the person's agents were allowed to send ({status})", payload)
    status, agreement, payload = console(person, "GET", f"/workspaces/{workspace}/agreements/{draft['id']}")
    request = (agreement or {}).get("sendRequest") or {}
    digest = request.get("digest") or {}
    if status != 200 or request.get("state") != "pending" or not request.get("canApprove") or len(digest.get("sha256", "")) != 64 \
            or not digest.get("recipients") or not digest.get("documents"):
        fail(f"the agreement answered {status} without the pending send request and what it sends", payload)
    status, agreement, payload = console(person, "POST", request["urls"]["decline"], {"reason": "E2E: not yet"})
    if status != 200 or ((agreement or {}).get("sendRequest") or {}).get("state") != "declined":
        fail(f"declining the send request answered {status}", payload)
    status, result, payload = tool("get_envelope", {"envelope": draft["id"]})
    read = (result.get("structuredContent") or {}).get("send_request") or {}
    if status != 200 or result.get("isError") or read.get("state") != "declined" or read.get("decline_reason") != "E2E: not yet":
        fail(f"get_envelope answered {status} without the declined request and its reason", payload)
    send = {"envelope": draft["id"], "idempotency_key": "e2e-agent-send"}
    status, members, payload = console(person, "GET", f"/workspaces/{workspace}/members")
    mine = [row for row in (members or {}).get("members", []) if row.get("isYou")]
    if status != 200 or len(mine) != 1:
        fail(f"the members page answered {status} without the person's own row", payload)
    urls = members["urls"]
    status, members, payload = console(person, "PUT", urls["memberAgentPermissions"].replace(urls["placeholder"], mine[0]["publicId"]), {"send_ceiling": True})
    mine = [row for row in (members or {}).get("members", []) if row.get("isYou")]
    if status != 200 or not mine or not mine[0].get("agentPermissions", {}).get("maySend"):
        fail(f"allowing the person's agents to send answered {status}", payload)
    status, result, payload = tool("send_envelope", send)
    if status != 200 or result.get("isError") or (result.get("structuredContent") or {}).get("state") != "sent":
        fail(f"send_envelope answered {status}", payload)

    # 12. The Connected agents page lists the connection; the person disconnects it there.
    status, page_state, payload = console(person, "GET", f"/workspaces/{workspace}/agents")
    rows = [row for row in (page_state or {}).get("connections", []) if row.get("client", {}).get("id") == client_id]
    # Each connection lists every grant its live tokens hold, one per protected resource.
    mcp_grants = [grant for grant in (rows[0].get("grants", []) if rows else []) if grant.get("resource") == "mcp"]
    if status != 200 or len(rows) != 1 or not mcp_grants or "mcp:use" not in mcp_grants[0].get("scopes", []) or not rows[0].get("disconnectUrl"):
        fail(f"the Connected agents page answered {status} without this connection", payload)
    status, page_state, payload = console(person, "DELETE", rows[0]["disconnectUrl"])
    if status != 200 or any(row.get("client", {}).get("id") == client_id for row in (page_state or {}).get("connections", [])):
        fail(f"disconnecting answered {status}", payload)

    # 13. Disconnected: the token is refused at once, and it cannot be renewed.
    status, _, _, payload = json_call(client, "POST", "/api/v1/mcp", initialize, {**mcp_headers, **bearer})
    if status != 401:
        fail(f"the MCP endpoint accepted a disconnected token ({status})", payload)
    status, _, page = client.request("POST", server["token_endpoint"], urllib.parse.urlencode({
        "grant_type": "refresh_token", "client_id": client_id, "refresh_token": tokens["refresh_token"],
    }).encode(), {"Content-Type": "application/x-www-form-urlencoded", "Accept": "application/json"})
    if status == 200:
        fail("a disconnected connection refreshed its token", page)
    print(f"OAuth: listed contracts, drafted {draft['id']}, asked to send and was declined, sent it, disconnected {client_id}", file=sys.stderr)
    print(f"{client_id} {draft['id']}")


def main() -> None:
    parser = argparse.ArgumentParser()
    sub = parser.add_subparsers(dest="command", required=True)

    p = sub.add_parser("send")
    p.add_argument("--base", required=True)
    p.add_argument("--ca", required=True)
    p.add_argument("--key", required=True)
    p.add_argument("--pdf", required=True)
    p.add_argument("--email", required=True)
    p.set_defaults(run=send)

    p = sub.add_parser("sign")
    p.add_argument("--base", required=True)
    p.add_argument("--ca", required=True)
    p.add_argument("--url", required=True)
    p.set_defaults(run=sign)

    p = sub.add_parser("download")
    p.add_argument("--base", required=True)
    p.add_argument("--ca", required=True)
    p.add_argument("--key", required=True)
    p.add_argument("--envelope", required=True)
    p.add_argument("--sha256", required=True)
    p.set_defaults(run=download)

    p = sub.add_parser("oauth")
    p.add_argument("--base", required=True)
    p.add_argument("--ca", required=True)
    p.add_argument("--email", required=True)
    p.add_argument("--password", required=True)
    p.add_argument("--workspace", required=True)
    p.add_argument("--template-pdf", required=True)
    p.add_argument("--template-schema", required=True)
    p.set_defaults(run=oauth)

    args = parser.parse_args()
    trust(args.ca)
    args.run(args)


if __name__ == "__main__":
    main()
