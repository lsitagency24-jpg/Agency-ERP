#!/usr/bin/env python3
"""Builds the locked Master Certificate Template from the owner's original certificate PDF (LSIT-010F-02).

Usage: build_master.py ORIGINAL.pdf OUT.pdf
Keeps ALL static artwork (vector shapes, watermark, logo, signatures, ornaments, fixed wording).
Removes (does not cover) only the student-specific text operators from the page content stream, and drops
every part of the file that could still carry the sample student: document info, XMP metadata,
Illustrator private data (PieceInfo), the page thumbnail and the old modification date.
"""
import re, sys
from pypdf import PdfReader, PdfWriter
from pypdf.generic import DecodedStreamObject, NameObject

src, out = sys.argv[1], sys.argv[2]
r = PdfReader(src)
page = r.pages[0]
data = page.get_contents().get_data().decode('latin1')

def cut(pattern, repl, label, flags=re.S):
    global data
    new, n = re.subn(pattern, repl, data, count=1, flags=flags)
    if n != 1:
        sys.exit('template does not match the expected original: ' + label)
    data = new

# 1 student name (Roboto-Medium, uppercase in the box)
cut(r'\[\(M\)0\.5 \(D\)53\.4 \(\. KAM\)0\.5 \(RUL \)0\.5 \(H\)-9\.3 \(ASAN\)\]TJ', '', 'name')
# 2 father / mother / date of birth: keep the labels, drop the values (glyph ids 001D 0003 = ": ")
cut(r'(\[<002900440057004B00480055>-36\.8 <00B6>55\.2 <005600030031004400500048001D0003)[0-9A-F]+>\]TJ', r'\1>]TJ', 'father')
cut(r'(\[<003000520057004B00480055>-37 <00B6>55\.2 <005600030031004400500048001D0003)[0-9A-F]+>\]TJ', r'\1>]TJ', 'mother')
cut(r'(<002700440057004800030032004900030025004C00550057004B001D0003)[0-9A-F]+>Tj', r'\1>Tj', 'dob')
# 3 verification code line, issue date line
cut(r'\[\(VE\)0\.5 \(RIFY: LSI\)13\.7 \(T1234\)\]TJ', '', 'verify')
cut(r'\[\(ISSUE\)0\.5 \(: \)0\.5 \(09-12-2026 \)\]TJ', '', 'issue')
# 4 course name and duration line (centred, rebuilt by the generator)
cut(r'\[\(\\223Micr\)18\.2 \(osoft Office\\224\)\]TJ', '', 'course')
cut(r'-0\.06 Tw <0003000B0037004B00550048004800030030005200510057004B000C000300260052005800550056004800030026004800550057004C0049004C004600440057004C005200510011>Tj', '', 'duration')

w = PdfWriter()
for k in ('/PieceInfo', '/Thumb', '/LastModified'):
    if k in page:
        del page[k]
stream = DecodedStreamObject()
stream.set_data(data.encode('latin1'))
page[NameObject('/Contents')] = w._add_object(stream)
w.add_page(page)
w.add_metadata({'/Title': 'LSIT Master Certificate Template', '/Producer': 'LSIT Business OS'})
w.write(out)
print('master written', out)
