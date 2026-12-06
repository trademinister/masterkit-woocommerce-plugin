"""Убрать из .pot/.po строки, на которые ссылается только код модуля (сборка без модуля).

python3 -I bin/strip-module-po.py <prefix> <file.po> [<file.po> …] — prefix, например «src/Billing/».
Запись остаётся, если у неё есть ссылка вне модуля; ссылки на модуль из неё удаляются.
Печатает msgid удалённых записей (по одному JSON-строке на строку) — их не должно быть в архиве.
"""
import json
import re
import sys


def entries(text):
    return re.split(r'\n\n(?=(?:#|msgid|msgctxt))', text.strip('\n'))


def msgid_of(block):
    m = re.search(r'^msgid ((?:".*"\n?)+)', block, re.M)
    if not m:
        return None
    parts = re.findall(r'"((?:[^"\\]|\\.)*)"', m.group(1))
    return ''.join(parts).encode('utf-8').decode('unicode_escape').encode('latin-1').decode('utf-8')


def main():
    prefix, files = sys.argv[1], sys.argv[2:]
    removed = set()
    for path in files:
        out = []
        for block in entries(open(path, encoding='utf-8').read()):
            lines = block.split('\n')
            refs = [r for l in lines if l.startswith('#: ') for r in l[3:].split()]
            if refs:
                keep = [r for r in refs if not r.startswith(prefix)]
                if not keep:
                    mid = msgid_of(block)
                    if mid:
                        removed.add(mid)
                    continue
                lines = [l for l in lines if not l.startswith('#: ')]
                head = [l for l in lines if l.startswith('#')]
                rest = [l for l in lines if not l.startswith('#')]
                lines = head + ['#: ' + ' '.join(keep)] + rest
            out.append('\n'.join(lines))
        open(path, 'w', encoding='utf-8').write('\n\n'.join(out) + '\n')
    for mid in sorted(removed):
        print(json.dumps(mid, ensure_ascii=False))


main()
