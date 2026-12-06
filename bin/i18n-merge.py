"""Собирает uk.po из .pot и словаря bin/i18n-uk.json; выход 1, если перевода нет."""
import json, re, sys
pot, po, dic = sys.argv[1:4]
tr = json.load(open(dic, encoding='utf-8'))
src = open(pot, encoding='utf-8').read()
header, *entries = src.split('\n\n')
header = header.replace('"Language-Team: LANGUAGE <LL@li.org>\\n"', '"Language-Team: Ukrainian\\n"\n"Language: uk\\n"\n"Plural-Forms: nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);\\n"')
missing, out = [], [header]
for e in entries:
    m = re.search(r'^msgid "(.*)"$', e, re.M)
    if not m:
        out.append(e); continue
    msgid = m.group(1)
    if msgid not in tr:
        missing.append(msgid); continue
    if isinstance(tr[msgid], list):
        # _n(): три формы uk (Plural-Forms выше).
        forms = '\n'.join('msgstr[%d] %s' % (i, json.dumps(f, ensure_ascii=False)) for i, f in enumerate(tr[msgid]))
        out.append(re.sub(r'^msgstr\[0\] ""\nmsgstr\[1\] ""$', lambda _: forms, e, flags=re.M))
        continue
    out.append(re.sub(r'^msgstr ""$', 'msgstr ' + json.dumps(tr[msgid], ensure_ascii=False), e, flags=re.M))
if missing:
    print('Нет перевода uk:', *missing, sep='\n  '); sys.exit(1)
open(po, 'w', encoding='utf-8').write('\n\n'.join(out))
print('uk.po:', len(entries), 'строк')
