"""Verify the installed Windows system prompts against the exact offline pack."""
import hashlib
import json
from pathlib import Path
import sys


def digest(path):
    assert path.is_file() and not path.is_symlink()
    with path.open('rb') as stream:
        return hashlib.file_digest(stream, 'sha256').digest()


def verify(package, sounds):
    manifest = package / 'voices' / '1.0.2' / 'pack.json'
    assert digest(manifest) == digest(sounds / 'openwebpbx' / 'voice-pack.json')
    prompts = json.loads(manifest.read_text(encoding='utf-8'))['files']
    assert len(prompts) == 4915
    for name, prompt in prompts.items():
        file = sounds / name
        assert file.suffix.lower() == '.wav' and file.resolve().is_relative_to(sounds.resolve())
        assert digest(file).hex() == prompt['sha256']
    print(len(prompts))


if __name__ == '__main__':
    verify(Path(sys.argv[1]), Path('C:/Program Files/FreeSWITCH/sounds'))
