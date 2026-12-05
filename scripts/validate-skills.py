#!/usr/bin/env python3
"""Validate repository skill frontmatter, size, names and referenced source paths."""

from pathlib import Path
import re

import yaml

ROOT = Path(__file__).resolve().parents[1]
EXPECTED = {
    "codebase-navigation", "invoice-engine", "payment-integrity", "cancellation-refund",
    "multibranch-access", "accounting-ledger", "security", "persian-ui", "deployment-guard",
}


def main():
    skills = sorted((ROOT / ".agents/skills").glob("sodoryar-*/SKILL.md"))
    assert {path.parent.name.removeprefix("sodoryar-") for path in skills} == EXPECTED
    for path in skills:
        text = path.read_text(encoding="utf-8")
        assert text.startswith("---\n"), f"Missing frontmatter: {path}"
        _, frontmatter, body = text.split("---", 2)
        metadata = yaml.safe_load(frontmatter)
        name = metadata["name"]
        assert name == path.parent.name and len(name) <= 64
        assert re.fullmatch(r"[a-z0-9]+(?:-[a-z0-9]+)*", name)
        assert isinstance(metadata["description"], str) and metadata["description"].strip()
        assert 100 < len(body.encode()) < 6000, f"Skill too short or bloated: {name}"
        assert not re.search(r"\bTODO\b|\[INSERT|\[REPLACE", body), f"Unfinished skill: {name}"
        for source in re.findall(r"`((?:src|public|tests|integration|scripts|docs|database|\.github)/[^` *]+)`", body):
            assert (ROOT / source).exists(), f"Missing reference in {name}: {source}"
    print(f"Validated {len(skills)} concise repository skills")


if __name__ == "__main__":
    main()
