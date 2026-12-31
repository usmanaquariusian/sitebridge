from pathlib import Path
import os
import subprocess

cmd = [os.getenv("PHP_BIN", "php"), "-n", "-d", "memory_limit=24M",
       str(Path(__file__).with_name("stream.php"))]
with subprocess.Popen(cmd, stdout=subprocess.PIPE) as proc:
    if proc.stdout.read(4) != b"SBC1":
        raise RuntimeError("Unexpected response prefix")
    for i in range(96):
        if proc.stdout.read(524288) != bytes([i]) * 524288:
            raise RuntimeError(f"Corrupt or truncated block {i}")
    if proc.stdout.read(1) or proc.wait():
        raise RuntimeError("Unexpected response suffix or PHP failure")
expected = b'a' * 128 + b'\n{"field":"<a>&"}'
if subprocess.check_output(cmd + ['signed']) != expected:
    raise RuntimeError("Signed attachment changed")
print("Signed attachment streamed intact")
print("48 MiB streamed intact with nested buffers and 24 MiB PHP memory limit")
