"""Transforme le HTML lu sur l'entrée standard en pages PNG de la taille de l'écran.

Écrit {"pages": [PNG en base64, …]} ou {"error": "message pour l'utilisateur"}.
Arguments : largeur, hauteur, nombre de pages maximum.

Le HTML n'est pas fiable : aucun fichier ni adresse n'est chargé (seules les images
« data: » le sont), et le processus a un temps et une mémoire limités.
"""

import base64
import json
import re
import resource
import subprocess
import sys
import tempfile
from pathlib import Path

CPU_SECONDS = 15
MEMORY_BYTES = 768 * 1024 * 1024
FILE_BYTES = 32 * 1024 * 1024

# Fond noir : les LED y sont éteintes
BASE_CSS = """
@page { size: %dpx %dpx !important; margin: 0 !important; background: #000 }
html { color: #fff; font: bold 24px/1.2 "DejaVu Sans"; overflow-wrap: anywhere }
body { margin: 0; padding: 0 6px }
h1, h2, h3, p, ul, ol { margin: 0 }
a { color: inherit }
h1 { font-size: 40px } h2 { font-size: 32px } h3 { font-size: 26px }
"""
# Un contenu qui tient sur une page est centré en hauteur
CENTERED_CSS = """
body { display: grid; align-content: center; height: %dpx }
"""


class Refused(Exception):
    """Erreur expliquée à l'utilisateur."""


def render(source: str, width: int, height: int, max_pages: int) -> list[bytes]:
    from weasyprint import CSS, HTML
    from weasyprint.urls import URLFetcher

    fetcher = URLFetcher(allowed_protocols=("data",))

    def layout(markup: str, *css: str):
        sheets = [CSS(string=text, url_fetcher=fetcher) for text in css]
        return HTML(string=markup, url_fetcher=fetcher).render(stylesheets=sheets)

    base = BASE_CSS % (width, height)
    document = layout(source, base)
    if len(document.pages) > max_pages:
        raise Refused(f"Le contenu est trop long : {len(document.pages)} pages, {max_pages} maximum.")
    # Un document complet choisit lui-même sa mise en page
    if len(document.pages) == 1 and not re.search(r"<(!doctype|html|head|body)\b", source, re.I):
        centered = layout(f"<div>{source}</div>", base, CENTERED_CSS % height)
        if len(centered.pages) == 1:
            document = centered
    if any((round(page.width), round(page.height)) != (width, height) for page in document.pages):
        raise Refused("Le contenu ne doit pas changer la taille de la page (@page).")

    with tempfile.TemporaryDirectory() as folder:
        pdf = Path(folder, "pages.pdf")
        document.write_pdf(pdf)
        # 96 points par pouce : un pixel CSS donne un pixel de l'écran
        subprocess.run(
            ["pdftoppm", "-png", "-r", "96", str(pdf), str(Path(folder, "page"))],
            check=True,
            stdout=subprocess.DEVNULL,
            timeout=CPU_SECONDS,
        )
        return [path.read_bytes() for path in sorted(Path(folder).glob("page-*.png"))]


def main() -> int:
    resource.setrlimit(resource.RLIMIT_CPU, (CPU_SECONDS, CPU_SECONDS))
    resource.setrlimit(resource.RLIMIT_AS, (MEMORY_BYTES, MEMORY_BYTES))
    resource.setrlimit(resource.RLIMIT_FSIZE, (FILE_BYTES, FILE_BYTES))
    width, height, max_pages = map(int, sys.argv[1:4])
    source = sys.stdin.buffer.read().decode("utf-8", "replace")
    try:
        pages = render(source, width, height, max_pages)
    except Refused as exc:
        json.dump({"error": str(exc)}, sys.stdout)
        return 0
    json.dump({"pages": [base64.b64encode(page).decode("ascii") for page in pages]}, sys.stdout)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
