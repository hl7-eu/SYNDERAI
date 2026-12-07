#!/usr/bin/env python3
"""
Structural check for the SYNDERAI FSH/Twig templates.

    python3 check_twig_templates.py twig/templates
    python3 check_twig_templates.py twig/templates templates    # several roots

Exit 0 when clean, 1 on failures.

WHY THIS EXISTS
    A Twig comment ends at the first closing tag, and comments do not nest.
    Writing a closing comment tag inside a comment — in an example, in prose
    about Twig itself — silently ends the comment there. Everything after it
    becomes live template text, and in these templates that means the header
    prose and its %%FSH%% / %%HEAD%% / %%HTML%% mentions get emitted as real
    section markers. The FSH pre-processor then splits on the wrong markers and
    dies with "Undefined array key 1".

    That happened twice: once in the original
    provider-as-requester-eu-lab.fsh.twig, where a live Practitioner block sat
    below a comment everyone believed was open, and once in the fix for it.
    A balance count of opening against closing tags does NOT catch this — the
    counts stay equal. What matters is WHERE the first closing tag falls.

CHECKS
    1. Section markers that are live must sit at the start of a line. Real
       markers always do. A marker mentioned mid-sentence in header prose only
       becomes live when the comment around it ended early, so this catches the
       damage directly, without assuming which markers a template should have.
       Frames carry %%FSH%%, partials carry %%HEAD%%/%%HTML%%, and the CDA
       templates carry none — so counting them is not a check, only their
       position is.
    2. No unterminated comment.
    3. Control tags (if/for) balance.
    4. FSH rules are indented in multiples of two spaces — in the SOURCE.
    5. A tag-only line that leaves stray whitespace between its tags, directly
       above an FSH rule. The rendered output puts that whitespace at the head
       of the rule, which then violates check 4 in the OUTPUT while the source
       looks fine. "{% set x = 1 %} {# why #}" above a rule did exactly that,
       once per file, 15 errors in run 6.
    6. Advisory: a comment containing a second opening tag before it closes.
       Usually harmless prose about Twig, occasionally the early close above —
       reported as a note, not a failure.

Standard library only.
"""

import os
import re
import sys

MARKERS = ("%%FSH%%", "%%HEAD%%", "%%HTML%%")
OPENERS = {"if": "endif", "for": "endfor", "macro": "endmacro", "apply": "endapply"}

failures = 0


def line_of(text, index):
    return text[:index].count("\n") + 1


def mask_comments(text):
    """Blank out comment bodies, preserving line structure."""
    return re.sub(r"\{#.*?#\}", lambda m: re.sub(r"[^\n]", " ", m.group(0)), text,
                  flags=re.S)


def check(path):
    global failures
    text = open(path, encoding="utf-8", errors="replace").read()
    rel = path
    problems = []

    notes = []

    # 2. Unterminated comments, and the advisory in 5.
    pos = 0
    while True:
        i = text.find("{#", pos)
        if i < 0:
            break
        j = text.find("#}", i + 2)
        if j < 0:
            problems.append(f"unterminated comment opened at line {line_of(text, i)}")
            break
        if "{#" in text[i + 2:j]:
            notes.append(
                f"comment opened at line {line_of(text, i)} mentions another opening "
                f"tag before closing at line {line_of(text, j)} — harmless if that "
                "close is where you meant it")
        pos = j + 2

    masked = mask_comments(text)

    # 1. Live section markers must start their line.
    for marker in MARKERS:
        for m in re.finditer(re.escape(marker), masked):
            start = masked.rfind("\n", 0, m.start()) + 1
            if masked[start:m.start()].strip():
                problems.append(
                    f"{marker} at line {line_of(masked, m.start())} is live but not at "
                    "the start of its line — a comment above it probably ended early, "
                    "and header prose is being emitted as template output")

    # 3. Control tags.
    stack = []
    for m in re.finditer(r"\{%-?\s*(\w+)", masked):
        tag = m.group(1)
        if tag in OPENERS:
            stack.append((tag, line_of(masked, m.start())))
        elif tag.startswith("end"):
            if not stack or OPENERS[stack[-1][0]] != tag:
                problems.append(f"unmatched {{% {tag} %}} at line {line_of(masked, m.start())}")
            else:
                stack.pop()
    for tag, line in stack:
        problems.append(f"unclosed {{% {tag} %}} opened at line {line}")

    # 4. FSH indentation.
    for lineno, line in enumerate(masked.split("\n"), 1):
        m = re.match(r"^( +)\*", line)
        if m and len(m.group(1)) % 2:
            problems.append(f"FSH rule indented {len(m.group(1))} space(s) at line "
                            f"{lineno} — must be a multiple of 2")

    # 5. Tag-only lines that leave whitespace behind, right above an FSH rule.
    #    Runs on the MASKED text: a line inside a header comment is prose about
    #    templating, never rendered, and must not be reported. Masking turns
    #    such lines into pure whitespace, so they drop out on their own.
    masked_lines = masked.split("\n")
    for lineno, line in enumerate(masked_lines, 1):
        if not line.strip():
            continue          # blank, or a line that was comment body
        residue = re.sub(r"\{%.*?%\}", "", line)
        if residue == line or residue.strip():
            continue          # not tag-only, or carries real text
        if not residue:
            continue          # tags are flush against each other, nothing leaks
        nxt = masked_lines[lineno] if lineno < len(masked_lines) else ""
        if nxt.lstrip().startswith("*"):
            problems.append(
                f"line {lineno} is tags only but leaves {len(residue)} space(s) "
                "between them, and the next line is an FSH rule — the rendered "
                "output starts that rule with those spaces. Put the comment on "
                "its own line.")

    if problems:
        failures += 1
        print(f"FAIL  {rel}")
        for p in problems:
            print(f"        {p}")
        for n in notes:
            print(f"        note: {n}")
    elif notes and os.environ.get("TWIGCHECK_VERBOSE"):
        print(f"ok    {rel}")
        for n in notes:
            print(f"        note: {n}")
    return not problems


def main():
    roots = sys.argv[1:] or ["."]
    files = []
    for root in roots:
        if os.path.isfile(root):
            files.append(root)
            continue
        for dirpath, _dirs, names in os.walk(root):
            for name in sorted(names):
                if name.endswith(".twig"):
                    files.append(os.path.join(dirpath, name))
    if not files:
        sys.exit("no .twig files found")

    print(f"Checking {len(files)} template(s)\n")
    for path in sorted(files):
        check(path)

    if failures:
        print(f"\n{failures} of {len(files)} template(s) failed")
        return 1
    print(f"all {len(files)} template(s) clean")
    return 0


if __name__ == "__main__":
    sys.exit(main())
