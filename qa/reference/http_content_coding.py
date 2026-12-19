"""Independent standard Brotli and Zstandard representations for the HTTP codec probes."""
import sys
from compression import zstd

import brotli

coding, operation = sys.argv[1:]
codec = {"br": brotli, "zstd": zstd}[coding]
transform = {"encode": codec.compress, "decode": codec.decompress}[operation]
sys.stdout.buffer.write(transform(sys.stdin.buffer.read()))
