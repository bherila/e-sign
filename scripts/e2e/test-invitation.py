"""Read the current synthetic signer's message from the local CI Mailpit service."""
import http.client
import json
import re
import sys
import time
from html.parser import HTMLParser


def fixture(path):
    server = http.client.HTTPConnection("127.0.0.1", 18025, timeout=5)
    try:
        server.request("GET", "/api/v1/" + path)
        response = server.getresponse()
        if response.status != 200:
            raise SystemExit("Test mailbox unavailable")
        return json.load(response)
    finally:
        server.close()


class Invitation(HTMLParser):
    url = None

    def handle_starttag(self, tag, attrs):
        href = dict(attrs).get("href") or ""
        if tag == "a" and re.fullmatch(
            r"https://localhost:8443/sign/" + re.escape(sys.argv[1]) + r"/[a-zA-Z0-9_-]+", href
        ):
            self.url = href


for _ in range(15):
    for message in fixture("messages")["messages"]:
        if [to["Address"] for to in message["To"]] != ["signer@e2e.example.test"]:
            continue
        reader = Invitation()
        reader.feed(fixture("message/" + message["ID"])["HTML"])
        if reader.url:
            print(reader.url)
            sys.exit(0)
    time.sleep(1)
raise SystemExit("The synthetic invitation did not arrive")
