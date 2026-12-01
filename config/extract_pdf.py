# -*- coding: utf-8 -*-
"""
Helper script untuk ekstraksi teks dari PDF
Mendukung pypdfium2, pdfplumber, pdfminer, dan pypdf
"""
import sys
import io

# Pastikan stdout mendukung UTF-8 di Windows
if sys.stdout.encoding != 'utf-8':
    sys.stdout = io.TextIOWrapper(sys.stdout.buffer, encoding='utf-8', errors='replace')

if len(sys.argv) < 2:
    print("", end="")
    sys.exit(0)

pdf_path = sys.argv[1]
text_parts = []

# Prioritas 1: pypdfium2 (Super cepat & akurat)
try:
    import pypdfium2 as pdfium
    pdf = pdfium.PdfDocument(pdf_path)
    for page in pdf:
        txt = page.get_textpage().get_text_range()
        if txt:
            text_parts.append(txt)
    full_text = "\n".join(text_parts).strip()
    if len(full_text) > 30:
        print(full_text)
        sys.exit(0)
except Exception:
    pass

# Prioritas 2: pdfplumber
try:
    import pdfplumber
    with pdfplumber.open(pdf_path) as pdf:
        for page in pdf.pages:
            t = page.extract_text()
            if t:
                text_parts.append(t)
    full_text = "\n".join(text_parts).strip()
    if len(full_text) > 30:
        print(full_text)
        sys.exit(0)
except Exception:
    pass

# Prioritas 3: pypdf
try:
    import pypdf
    reader = pypdf.PdfReader(pdf_path)
    for page in reader.pages:
        t = page.extract_text()
        if t:
            text_parts.append(t)
    full_text = "\n".join(text_parts).strip()
    if len(full_text) > 30:
        print(full_text)
        sys.exit(0)
except Exception:
    pass

# Prioritas 4: pdfminer
try:
    from pdfminer.high_level import extract_text
    t = extract_text(pdf_path)
    if t and len(t.strip()) > 30:
        print(t.strip())
        sys.exit(0)
except Exception:
    pass

print("")
