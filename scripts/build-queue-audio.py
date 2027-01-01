"""Build the owner-authorized Persian announcement pack; development use only.

Requires PyAV and NumPy locally. Reads exact allowlisted ZIP entries without extraction.
No network, voice generator, customer data or runtime dependency is involved.
"""
import argparse
import hashlib
import io
import json
from pathlib import Path
import wave
import zipfile

import av
import numpy as np

parser = argparse.ArgumentParser()
parser.add_argument("archive", type=Path)
args = parser.parse_args()
target = Path(__file__).resolve().parents[1] / "public/assets/queue-audio"
target.mkdir(parents=True, exist_ok=True)
archive = zipfile.ZipFile(args.archive)


def decode(name):
    with av.open(io.BytesIO(archive.read(name))) as container:
        resampler = av.AudioResampler(format="s16", layout="mono", rate=16000)
        return np.concatenate([
            out.to_ndarray().flatten()
            for frame in container.decode(audio=0)
            for out in resampler.resample(frame)
        ])


def trimmed(samples):
    active = np.flatnonzero(np.abs(samples.astype(np.int32)) > 200)
    if len(active) == 0:
        raise ValueError("Silent source clip")
    return samples[max(0, active[0] - 800):min(len(samples), active[-1] + 801)]


def save(key, samples):
    samples = trimmed(samples).copy()
    fade = min(80, len(samples) // 2)
    samples[:fade] = (samples[:fade] * np.linspace(0, 1, fade)).astype(np.int16)
    samples[-fade:] = (samples[-fade:] * np.linspace(1, 0, fade)).astype(np.int16)
    with wave.open(str(target / (key + ".wav")), "wb") as out:
        out.setnchannels(1)
        out.setsampwidth(2)
        out.setframerate(16000)
        out.writeframes(samples.tobytes())


for number in range(1, 100):
    if number == 55:  # Absent from supplied ZIP; composed as 50 + conjunction + 5.
        continue
    name = f"{number:02d}.mp3" if number < 10 else f"{number}.mp3"
    samples=trimmed(decode(name))
    # 03/07 in the supplied archive contain entire counting sequences. Keep
    # only the initial spoken 3/7, before the measured silent inter-word gap.
    if number in (3,7):
        samples=samples[:int((1.6 if number==3 else 1.1)*16000)]
    save(str(number), samples)
save("100", decode("100.mp3"))
for number in [100, 200, 300, 400, 500, 600, 700, 800, 900,
               1000, 2000, 3000, 4000, 5000, 6000, 8000, 9000]:
    samples = trimmed(decode(f"{number} ....mp3"))
    save(f"{number}-join", samples)
    if number != 100:
        # The supplied hundreds/thousands clips end in Persian conjunction "va".
        save(str(number), samples[:-int(0.20 * 16000)])
phrase = decode("mix2.mp3")
for key, start, end in [("number", 0, 1.08), ("booth", 2.02, 3.31), ("please", 4.67, 6.4)]:
    save(key, phrase[int(start * 16000):int(end * 16000)])
save("and", decode("54.mp3")[int(0.96 * 16000):int(1.15 * 16000)])
manifest = {p.name: hashlib.sha256(p.read_bytes()).hexdigest() for p in sorted(target.glob("*.wav"))}
(target / "manifest.json").write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
print(f"Built {len(manifest)} owner-supplied speech clips; archive SHA256 {hashlib.sha256(args.archive.read_bytes()).hexdigest()}")
