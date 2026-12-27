import json
import pathlib
import re
import subprocess
workflow = pathlib.Path(".github/workflows/taxiranico-extension-release.yml").read_text()
pattern = r"jq -e --argjson count .*? '\n(.*?)\n\s*' <<<"
rule = re.search(pattern, workflow, flags=re.S).group(1)
def allowed(files, count=None):
    command = ["jq","-e","--argjson","count",str(len(files) if count is None else count),rule]
    return subprocess.run(command,input=json.dumps({"files":files}),text=True,capture_output=True).returncode == 0
css={"filename":"extension/taxiranico/panel.css"}
assert allowed([css])
for sensitive in ["src/auth.php","public/index.php",".github/workflows/taxiranico-extension-release.yml","extension/taxiranico/panel.js","setup/build-installer.ps1"]:
    assert not allowed([css,{"filename":sensitive}])
assert not allowed([dict(css,previous_filename="src/auth.php")])
assert not allowed([css],2)
assert not allowed([])
assert '--match-head-commit "$head_sha"' in workflow
assert "compare/$base_sha...$head_sha" in workflow
print("PASS immutable SHA/path scope gate (mixed, rename, truncated, empty)")
