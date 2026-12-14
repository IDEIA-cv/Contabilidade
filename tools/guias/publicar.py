#!/usr/bin/env python3
"""Põe o guia do utilizador em PDF dentro do programa (área de Ajuda), mais leve, e atualiza assets/guias/guias.js.

Depois de gerar os guias (ver gerar.mjs):
    python3 tools/guias/publicar.py /tmp/guias/IDEIA-Contabilidade-Guia-do-utilizador-v0.28.0.pdf

As capturas passam a 1100 px de largura em JPEG (qualidade 65): o guia de 13 MB fica com cerca de 5 MB, que vão em
todos os pacotes e atualizações. Precisa de: pip install pypdf pillow
"""
import os
import re
import sys

from PIL import Image
from pypdf import PdfReader, PdfWriter

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
DEST = os.path.join(ROOT, 'assets', 'guias')
NAME = 'IDEIA-Contabilidade-Guia-do-utilizador.pdf'
WIDTH = 1100
QUALITY = 65


def main(src):
    version = re.search(r"IDEIA_VERSION', '([^']+)'", open(os.path.join(ROOT, 'src', 'bootstrap.php'), encoding='utf-8').read()).group(1)
    m = re.search(r'-v(\d+\.\d+\.\d+)\.pdf$', src)
    if m and m.group(1) != version:
        print(f'Aviso: o guia é da versão {m.group(1)} e o programa está na {version}.')
    guide_version = m.group(1) if m else version
    writer = PdfWriter(clone_from=PdfReader(src))
    for page in writer.pages:
        for img in page.images:
            im = img.image
            if im.width > WIDTH:
                im = im.resize((WIDTH, round(im.height * WIDTH / im.width)), Image.LANCZOS)
            if im.mode not in ('RGB', 'L'):
                im = im.convert('RGB')
            img.replace(im, quality=QUALITY)
    writer.compress_identical_objects()
    os.makedirs(DEST, exist_ok=True)
    out = os.path.join(DEST, NAME)
    with open(out, 'wb') as f:
        writer.write(f)
    size = os.path.getsize(out)
    pages = len(PdfReader(out).pages)
    with open(os.path.join(DEST, 'guias.js'), 'w', encoding='utf-8') as f:
        f.write('// Guias em PDF que vêm com o programa (área de Ajuda → Contacto, guia e versão). Gerado por tools/guias/publicar.py;\n'
                '// não edite à mão. O guia é de uma versão: a ajuda de cada ecrã (assets/js/help.js) está sempre atualizada.\n'
                'export const GUIAS = {\n'
                f"  utilizador: {{ ficheiro: '{NAME}', versao: '{guide_version}', paginas: {pages}, bytes: {size} }},\n"
                '};\n')
    print(f'{out}: {pages} páginas, {size / 1048576:.1f} MB (versão {guide_version})')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not os.path.isfile(sys.argv[1]):
        sys.exit('Uso: python3 tools/guias/publicar.py <guia do utilizador em PDF, gerado por gerar.mjs>')
    main(sys.argv[1])
