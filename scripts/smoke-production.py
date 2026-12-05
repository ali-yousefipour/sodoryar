#!/usr/bin/env python3
"""Read-only HTTPS smoke test; no credentials, login attempts or financial writes."""

import json
from urllib.error import HTTPError
from urllib.request import HTTPRedirectHandler, build_opener

ORIGIN = "https://taxiranico.ir"


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def main():
    opener = build_opener(NoRedirect())
    with opener.open(ORIGIN + "/?page=login", timeout=20) as response:
        body = response.read(2_000_000).decode("utf-8")
        assert response.status == 200 and 'class="login-layout"' in body, "Login page missing or PHP error"
        assert "Fatal error" not in body and "Parse error" not in body
        assert response.headers.get("Content-Security-Policy"), "Missing CSP"
    with opener.open(ORIGIN + "/sodoryar-version.json", timeout=20) as response:
        version = json.loads(response.read(4096))["commit"]
        assert len(version) == 40 and all(c in "0123456789abcdef" for c in version)
    for path in ("/_private/src/bootstrap.php", "/_private/.env.example", "/_private/.sodoryar-instance"):
        try:
            with opener.open(ORIGIN + path, timeout=20):
                raise AssertionError(f"Private path exposed: {path}")
        except HTTPError as error:
            assert error.code in (403, 404, 410), f"Unexpected status {error.code}: {path}"
    print(f"Production read-only smoke passed; deployed commit {version}")


if __name__ == "__main__":
    main()
