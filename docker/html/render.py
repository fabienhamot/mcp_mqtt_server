"""Transforme le HTML lu sur l'entrée standard en pages PNG de la taille de l'écran.

Écrit {"pages": [PNG en base64, …], "zones": […], "previews": […]} ou {"error": "…"}.
Arguments : largeur, hauteur, nombre de pages maximum, fuseau horaire de l'aperçu,
polices de la bibliothèque en JSON ([{"name", "path", "url"}], seuls fichiers lisibles).

Les macros du texte ({time}, {date}…, mêmes règles que src/macros.py sur le Pi)
deviennent des zones : les pages sont dessinées sans elles, et le Pi écrit leur
texte à jour par-dessus. « previews » montre les pages avec un exemple de valeur.

Le HTML n'est pas fiable : aucun fichier ni adresse n'est chargé (seules les images
« data: » le sont), et le processus a un temps et une mémoire limités.
"""

import base64
import html
import json
import re
import resource
import subprocess
import sys
import tempfile
from datetime import datetime
from pathlib import Path
from zoneinfo import ZoneInfo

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


# Texte caché : la page garde sa place, le Pi l'écrit
HIDDEN_MACROS_CSS = "[data-led-macro] { color: transparent !important; text-shadow: none !important }"
MAX_ZONES = 40

MACRO = re.compile(r"\{\{|\}\}|\{([A-Za-z]\w*)(?::([^{}]*))?\}")
# Commentaires, styles et scripts, puis balises : les macros ne sont cherchées qu'entre elles
MARKUP = re.compile(r"<!--.*?-->|<(style|script|textarea|title)\b.*?</\1\s*>|<[^>]*>", re.S | re.I)

WEEKDAYS = ("lundi", "mardi", "mercredi", "jeudi", "vendredi", "samedi", "dimanche")
MONTHS = (
    "janvier", "février", "mars", "avril", "mai", "juin",
    "juillet", "août", "septembre", "octobre", "novembre", "décembre",
)
SHORT_MONTHS = (
    "janv.", "févr.", "mars", "avr.", "mai", "juin",
    "juil.", "août", "sept.", "oct.", "nov.", "déc.",
)


class Refused(Exception):
    """Erreur expliquée à l'utilisateur."""


def strftime(pattern: str, now: datetime) -> str:
    names = {
        "%A": WEEKDAYS[now.weekday()],
        "%a": WEEKDAYS[now.weekday()][:3] + ".",
        "%B": MONTHS[now.month - 1],
        "%b": SHORT_MONTHS[now.month - 1],
    }
    parts = [re.sub(r"%[AaBb]", lambda m: names[m.group()].replace("%", "%%"), part) for part in pattern.split("%%")]
    return now.strftime("%%".join(parts))


def countdown(argument: str | None, now: datetime) -> str:
    if not argument:
        raise ValueError("date manquante")
    seconds = max(0, int((datetime.fromisoformat(argument.strip()) - now.replace(tzinfo=None)).total_seconds()))
    days, rest = divmod(seconds, 86400)
    hours, rest = divmod(rest, 3600)
    return f"{days} j {hours} h" if days else f"{hours:02d}:{rest // 60:02d}:{rest % 60:02d}"


MACROS = {
    "time": lambda argument, now: strftime(argument or "%H:%M", now),
    "date": lambda argument, now: strftime(argument or "%d/%m/%Y", now),
    "weekday": lambda _argument, now: WEEKDAYS[now.weekday()],
    "month": lambda _argument, now: MONTHS[now.month - 1],
    "year": lambda _argument, now: str(now.year),
    "countdown": countdown,
}


def mark_macros(source: str, now: datetime) -> tuple[str, list[str]]:
    """Entoure chaque macro du texte d'un élément repérable, garni d'une valeur d'exemple."""
    macros: list[str] = []

    def replace(match: re.Match[str]) -> str:
        if match.group() in ("{{", "}}"):
            return match.group()[0]
        name, argument = match.group(1), match.group(2)
        macro = MACROS.get(name.lower())
        if macro is None:
            return match.group()
        argument = None if argument is None else html.unescape(argument)
        try:
            sample = macro(argument, now)
        except ValueError:
            return match.group()
        if name[0].isupper():
            sample = sample[:1].upper() + sample[1:]
        text = html.unescape(match.group())
        if len(text) > 200:
            raise Refused("Une macro dépasse 200 caractères.")
        macros.append(text)
        return f'<span data-led-macro="{len(macros) - 1}" style="white-space: nowrap">{html.escape(sample)}</span>'

    pieces = []
    position = 0
    for tag in MARKUP.finditer(source):
        pieces.append(MACRO.sub(replace, source[position:tag.start()]))
        pieces.append(tag.group())
        position = tag.end()
    pieces.append(MACRO.sub(replace, source[position:]))
    if len(macros) > MAX_ZONES:
        raise Refused(f"Trop de macros : {len(macros)}, {MAX_ZONES} au maximum.")
    return "".join(pieces), macros


def font_faces(fonts: list[dict]) -> str:
    """Règles @font-face des polices de la bibliothèque.

    Un seul fichier par police, déclaré pour chaque graisse : sinon WeasyPrint
    grossirait lui-même le gras, et le Pi, qui utilise le fichier tel quel, non.
    """
    return "".join(
        f'@font-face {{ font-family: "{font["name"]}"; src: url("{Path(font["path"]).as_uri()}");'
        f" font-weight: {weight} }}\n"
        for font in fonts
        for weight in range(100, 1000, 100)
    )


def zones_of(document, macros: list[str], fonts: list[dict]) -> list[dict]:
    """Position et style de chaque macro, page par page, pour que le Pi l'écrive au même endroit."""
    zones = []

    def walk(box, page: int) -> None:
        element = getattr(box, "element", None)
        index = element.get("data-led-macro") if element is not None and hasattr(element, "get") else None
        if index is not None and type(box).__name__ == "TextBox":
            style = box.style
            family = " ".join(style["font_family"]).lower()
            font = "mono" if "mono" in family else "serif" if "serif" in family and "sans" not in family else "sans"
            font += "-bold" if style["font_weight"] >= 600 else ""
            # Police de la bibliothèque : la première demandée, comme WeasyPrint
            library = {item["name"].casefold(): item for item in fonts}.get(str(style["font_family"][0]).casefold())
            align = str(style["text_align_all"])
            red, green, blue = (round(channel * 255) for channel in style["color"].to("srgb").coordinates)
            zones.append({
                "text": macros[int(index)],
                "x": round(box.position_x),
                "baseline": round(box.position_y + box.baseline),
                "width": round(box.width),
                "size": max(4, min(256, round(style["font_size"]))),
                "color": [red, green, blue],
                "font": library["name"] if library else font,
                **({"font_url": library["url"]} if library else {}),
                "align": "center" if align == "center" else "right" if align in ("right", "end") else "left",
                "page": page,
            })
            return
        for child in getattr(box, "children", None) or []:
            walk(child, page)

    for page, document_page in enumerate(document.pages):
        walk(document_page._page_box, page)
    return zones


def render(
    source: str, width: int, height: int, max_pages: int, timezone: str = "UTC", fonts: list[dict] | None = None
) -> dict:
    """Pages à envoyer, zones des macros, et pages de l'aperçu."""
    try:
        now = datetime.now(ZoneInfo(timezone))
    except (ValueError, KeyError):
        now = datetime.now(ZoneInfo("UTC"))
    fonts = fonts or []
    faces = font_faces(fonts)
    files = {Path(font["path"]).as_uri() for font in fonts}
    marked, macros = mark_macros(source, now)
    if not macros:
        return {"pages": draw(marked, width, height, max_pages, faces, files=files)}
    # Même mise en page : seule la couleur des macros change
    previews, zones = draw(marked, width, height, max_pages, faces, collect=macros, files=files, fonts=fonts)
    pages = draw(marked, width, height, max_pages, faces + HIDDEN_MACROS_CSS, files=files)
    return {"pages": pages, "zones": zones, "previews": previews}


def draw(
    source: str,
    width: int,
    height: int,
    max_pages: int,
    extra_css: str = "",
    collect: list[str] | None = None,
    files: set[str] | None = None,
    fonts: list[dict] | None = None,
):
    from weasyprint import CSS, HTML
    from weasyprint.text.fonts import FontConfiguration
    from weasyprint.urls import URLFetcher

    allowed = files or set()

    class Fetcher(URLFetcher):
        """Images « data: », et les fichiers des polices de la bibliothèque, rien d'autre."""

        def fetch(self, url, headers=None):
            if url.lower().startswith("file:") and url not in allowed:
                raise ValueError(f"Fichier refusé : {url}")
            return super().fetch(url, headers)

    fetcher = Fetcher(allowed_protocols=("data", "file"))

    def layout(markup: str, *css: str):
        # Sans elle, les @font-face sont ignorées
        font_config = FontConfiguration()
        sheets = [CSS(string=text, url_fetcher=fetcher, font_config=font_config) for text in css]
        return HTML(string=markup, url_fetcher=fetcher).render(stylesheets=sheets, font_config=font_config)

    base = BASE_CSS % (width, height) + extra_css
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
        pages = [path.read_bytes() for path in sorted(Path(folder).glob("page-*.png"))]
    return pages if collect is None else (pages, zones_of(document, collect, fonts or []))


def main() -> int:
    resource.setrlimit(resource.RLIMIT_CPU, (CPU_SECONDS, CPU_SECONDS))
    resource.setrlimit(resource.RLIMIT_AS, (MEMORY_BYTES, MEMORY_BYTES))
    resource.setrlimit(resource.RLIMIT_FSIZE, (FILE_BYTES, FILE_BYTES))
    width, height, max_pages = map(int, sys.argv[1:4])
    timezone = sys.argv[4] if len(sys.argv) > 4 else "UTC"
    fonts = json.loads(sys.argv[5]) if len(sys.argv) > 5 else []
    source = sys.stdin.buffer.read().decode("utf-8", "replace")
    try:
        result = render(source, width, height, max_pages, timezone, fonts)
    except Refused as exc:
        json.dump({"error": str(exc)}, sys.stdout)
        return 0
    for key in ("pages", "previews"):
        if key in result:
            result[key] = [base64.b64encode(page).decode("ascii") for page in result[key]]
    json.dump(result, sys.stdout)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
