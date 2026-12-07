#!/usr/bin/env python3
"""
Parse every generated FHIR narrative as XML and report the ones that fail.

    python3 check_narratives.py run-5
    python3 check_narratives.py run-5 run-4 --quiet

Exit 0 when every narrative is well-formed, 1 otherwise.

WHY THIS EXISTS
    Resource.text.div is XHTML and is parsed as XML. A "<", ">" or "&" that is
    part of the DATA rather than the markup makes the whole div invalid, SUSHI
    refuses the assignment, and the mandatory div then reports as absent — one
    defect, three errors.

    The data that triggers it is ordinary: LOINC 11579-0 reads
    "Thyrotropin [Units/volume] in Serum or Plasma by Detection limit <= 0.05
    mIU/L". Any display carrying <, > or & does the same.

    It has now happened twice in unrelated places — once in the LAB observation
    Twig template (issue #109), once in the EPS recent-lab section built in PHP.
    Checking the code for unescaped interpolation only finds the spellings you
    thought of; checking the OUTPUT finds the defect whatever produced it. That
    is what this does: it is the same test SUSHI applies, run before SUSHI, over
    every narrative at once, and it names the file and the offending text.

Standard library only.
"""

import argparse
import glob
import os
import re
import sys
import xml.etree.ElementTree as ET

# text.div = """ ... """  and  text.div = "..."
BLOCK = re.compile(r'text\.div\s*=\s*"""\n(.*?)\n"""', re.S)
INLINE = re.compile(r'text\.div\s*=\s*"(?!"")((?:[^"\\]|\\.)*)"')


def unescape_fsh(value):
    return value.replace('\\"', '"').replace("\\\\", "\\")


def narratives(text):
    """Yield (kind, fragment, offset) for every narrative in an FSH file."""
    for m in BLOCK.finditer(text):
        yield "block", m.group(1), m.start(1)
    for m in INLINE.finditer(text):
        fragment = unescape_fsh(m.group(1)).strip()
        if fragment:
            yield "inline", fragment, m.start(1)


def point_at(fragment, message):
    """Turn 'line N, column M' from ElementTree into the offending snippet."""
    m = re.search(r"line (\d+), column (\d+)", message)
    if not m:
        return ""
    line, col = int(m.group(1)), int(m.group(2))
    lines = fragment.split("\n")
    if line - 1 >= len(lines):
        return ""
    text = lines[line - 1]
    start = max(0, col - 45)
    return text[start:col + 45].strip()


def main():
    parser = argparse.ArgumentParser(
        description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("roots", nargs="+", help="directories holding generated .fsh files")
    parser.add_argument("--quiet", action="store_true", help="only print failures")
    args = parser.parse_args()

    files = []
    for root in args.roots:
        if os.path.isfile(root):
            files.append(root)
        else:
            files.extend(sorted(glob.glob(os.path.join(root, "**", "*.fsh"),
                                          recursive=True)))
    if not files:
        sys.exit("no .fsh files found")

    total = 0
    failures = []
    for path in files:
        text = open(path, encoding="utf-8", errors="replace").read()
        for kind, fragment, offset in narratives(text):
            total += 1
            try:
                ET.fromstring(fragment)
            except ET.ParseError as exc:
                lineno = text[:offset].count("\n") + 1
                failures.append((path, lineno, kind, str(exc), point_at(fragment, str(exc))))

    if not args.quiet:
        print(f"{len(files)} file(s), {total} narrative(s) checked\n")

    for path, lineno, kind, message, snippet in failures:
        print(f"FAIL  {path}:{lineno}  ({kind})")
        print(f"        {message}")
        if snippet:
            print(f"        near: …{snippet}…")
        print()

    if failures:
        print(f"{len(failures)} of {total} narrative(s) are not well-formed XML")
        return 1
    if not args.quiet:
        print(f"all {total} narrative(s) well-formed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
