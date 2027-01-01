"""Read-only verification of the exact permitted audio pack on the fixed production origin."""
import concurrent.futures
import hashlib
import json
from pathlib import Path
import urllib.request

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None

def main():
    manifest=json.loads((Path(__file__).resolve().parents[1]/'public/assets/queue-audio/manifest.json').read_text())
    def verify(item):
        name,expected=item
        if '/' in name or not name.endswith('.wav'):
            return False
        try:
            request=urllib.request.Request('https://taxiranico.ir/assets/queue-audio/'+name+'?sha='+expected,headers={'Cache-Control':'no-cache'})
            with urllib.request.build_opener(NoRedirect()).open(request,timeout=15) as response:
                data=response.read(250001)
                return len(data)<=250000 and hashlib.sha256(data).hexdigest()==expected
        except Exception:
            return False
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        results=list(pool.map(verify,manifest.items()))
    print('Verified hosted queue recordings: %d/%d'%(sum(results),len(results)))
    return 0 if results and all(results) else 1

if __name__=='__main__':
    raise SystemExit(main())
