#!/usr/bin/env python3
"""Writes a Markdown copy of an HTML page of docs/artifacts, for reading on GitHub.

Usage: bin/html2md.py <index.html> <README.md>, or make docs-md for every page.
Inline SVG diagrams are written next to the output as diagram-N.svg, with the page's CSS variables resolved.
"""
import html
import os
import re
import sys
from html.parser import HTMLParser

SRC, DST = sys.argv[1], sys.argv[2]
page = open(SRC, encoding='utf-8').read()
out_dir = os.path.dirname(DST)

# CSS variables, light values.
css_vars = {}
root = re.search(r':root\s*\{(.*?)\}', page, re.S)
for name, value in re.findall(r'--([a-z0-9-]+):([^;]+)', root.group(1) if root else ''):
    m = re.match(r'light-dark\(([^,]+),', value.strip())
    css_vars[name] = (m.group(1) if m else value).strip()


def resolve(svg: str) -> str:
    svg = re.sub(r'var\(--([a-z0-9-]+)\)', lambda m: css_vars.get(m.group(1), '#000'), svg)
    if 'xmlns=' not in svg[:200]:
        svg = svg.replace('<svg', '<svg xmlns="http://www.w3.org/2000/svg"', 1)
    # A white plate, so that the light colours stay readable in GitHub's dark mode.
    return re.sub(r'(<svg[^>]*>)', r'\1<rect width="100%" height="100%" fill="#ffffff"/>', svg, count=1)


svg_count = 0


def extract_svgs(text: str) -> str:
    def repl(m):
        global svg_count
        svg_count += 1
        name = f'diagram-{svg_count}.svg'
        open(os.path.join(out_dir, name), 'w', encoding='utf-8').write(resolve(m.group(0)) + '\n')
        label = re.search(r'aria-label="([^"]*)"', m.group(0))
        return f'<img src="{name}" alt="{label.group(1) if label else "Diagram"}">'
    return re.sub(r'<svg.*?</svg>', repl, text, flags=re.S)


body = page[page.find('<body'):]
body = re.sub(r'<script.*?</script>', '', body, flags=re.S)
body = extract_svgs(body)

LANGS = [('.yaml', 'yaml'), ('.yml', 'yaml'), ('.php', 'php'), ('.json', 'json'), ('.sql', 'sql'), ('.env', 'dotenv'), ('.env.local', 'dotenv')]


def lang_for(title: str, kind: str) -> str:
    first = title.split(' ')[0].lower().rstrip(',:')
    for ext, lang in LANGS:
        if first.endswith(ext):
            return lang
    return 'text' if kind == 'term' else ''


class Converter(HTMLParser):
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.out = []          # finished blocks
        self.buf = ''          # inline text of the current block
        self.stack = []        # (tag, attrs)
        self.skip = 0          # inside <button>, <head>...
        self.pre = None        # text of the current <pre>
        self.file_title = None
        self.code_kind = None  # 'term' or 'code'
        self.in_file = False
        self.lists = []        # 'ul' / 'ol' counters
        self.table = None      # list of rows
        self.row = None
        self.cell = None
        self.link = None
        self.pending_anchor = None
        self.after_bold = False
        self.step_number = False
        self.p_note = False
        self.note_div = False
        self.buf_before_file = ''

    def flush(self, prefix=''):
        text = re.sub(r'[ \t\n]+', ' ', self.buf).strip()
        if text:
            self.out.append(prefix + text)
        self.buf = ''

    def emit(self, s):
        if self.cell is not None:
            self.cell.append(s)
        else:
            self.buf += s

    def has_class(self, attrs, name):
        return name in (dict(attrs).get('class') or '').split()

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        self.stack.append((tag, attrs))
        if self.skip or tag in ('button', 'head', 'style'):
            self.skip += 1
            return
        if self.pre is not None:
            return
        if tag == 'section' and a.get('id'):
            self.pending_anchor = a['id']
        elif tag in ('h1', 'h2', 'h3'):
            self.flush()
        elif tag == 'p':
            self.flush()
            self.p_note = self.has_class(attrs, 'note') or self.has_class(attrs, 'callout')
        elif tag == 'div' and (self.has_class(attrs, 'term') or self.has_class(attrs, 'code')):
            self.flush()
            self.code_kind = 'term' if self.has_class(attrs, 'term') else 'code'
            self.file_title = None
        elif tag == 'div' and (self.has_class(attrs, 'note') or self.has_class(attrs, 'callout')):
            self.flush()
            self.note_div = True
        elif tag == 'div' and self.has_class(attrs, 'file'):
            self.in_file = True
            self.buf_before_file = self.buf
            self.buf = ''
        elif tag == 'pre':
            if self.in_file is False and self.file_title is None and self.code_kind is None:
                self.flush()
            self.pre = ''
        elif tag in ('ul', 'ol'):
            self.flush()
            self.lists.append(0 if tag == 'ol' else None)
        elif tag == 'li':
            self.flush()
            if self.lists and self.lists[-1] is not None:
                self.lists[-1] += 1
        elif tag == 'table':
            self.flush()
            self.table = []
        elif tag == 'tr':
            self.row = []
        elif tag in ('td', 'th'):
            self.cell = []
        elif tag == 'br':
            self.emit(' <br> ' if self.cell is not None else '  \n')
        elif tag in ('b', 'strong'):
            self.emit('**')
        elif tag in ('i', 'em'):
            self.emit('*')
        elif tag == 'code':
            self.emit('`')
        elif tag == 'span' and self.has_class(attrs, 'n'):
            self.step_number = True
        elif tag == 'span' and self.after_bold:
            self.emit(' ')
        elif tag == 'a' and a.get('href'):
            self.emit('[')
            self.link = a['href']
        elif tag == 'img':
            self.flush()
            self.out.append(f'![{a.get("alt", "")}]({a.get("src", "")})')
        elif tag == 'figcaption':
            self.flush()
        elif tag == 'nav':
            self.flush()
            self.out.append('**Contents**')
            self.lists.append(None)
        if tag != 'b':
            self.after_bold = False

    def handle_endtag(self, tag):
        attrs = []
        while self.stack:
            open_tag, attrs = self.stack.pop()
            if open_tag == tag:
                break
        if tag == 'div' and (self.has_class(attrs, 'term') or self.has_class(attrs, 'code')):
            self.code_kind = None
        if self.skip:
            self.skip -= 1
            return
        if self.pre is not None and tag != 'pre':
            return
        if tag in ('h1', 'h2', 'h3'):
            level = {'h1': '#', 'h2': '##', 'h3': '###'}[tag]
            if self.pending_anchor:
                self.out.append(f'<a id="{self.pending_anchor}"></a>')
                self.pending_anchor = None
            self.flush(level + ' ')
        elif tag == 'p':
            self.flush('> ' if self.p_note else '')
            self.p_note = False
        elif tag == 'div' and self.in_file:
            self.file_title = re.sub(r'\s+', ' ', self.buf).strip()
            self.buf = self.buf_before_file
            self.in_file = False
        elif tag == 'pre':
            code = html.unescape(self.pre).rstrip('\n')
            if self.file_title:
                self.out.append(f'**{self.file_title}**')
            fence = '````' if '```' in code else '```'
            self.out.append(f'{fence}{lang_for(self.file_title or "", self.code_kind or "")}\n{code}\n{fence}')
            self.pre = None
            self.file_title = None
        elif tag == 'div' and self.note_div:
            self.flush('> ')
            self.note_div = False
        elif tag == 'li':
            marker = f'{self.lists[-1]}.' if self.lists and self.lists[-1] is not None else '-'
            self.flush(marker + ' ')
        elif tag in ('ul', 'ol'):
            self.flush()
            self.lists.pop()
        elif tag in ('td', 'th'):
            text = re.sub(r'\s+', ' ', ''.join(self.cell)).strip().replace('|', '\\|')
            text = re.sub(r'\s*<br>\s*', '<br>', text)
            self.row.append(text)
            self.cell = None
        elif tag == 'tr':
            self.table.append(self.row)
            self.row = None
        elif tag == 'table':
            rows = self.table
            width = max(len(r) for r in rows)
            lines = ['| ' + ' | '.join(r + [''] * (width - len(r))) + ' |' for r in rows]
            lines.insert(1, '|' + '|'.join([' --- '] * width) + '|')
            self.out.append('\n'.join(lines))
            self.table = None
        elif tag == 'span' and self.step_number:
            self.emit('. ')
            self.step_number = False
        elif tag in ('b', 'strong'):
            self.emit('**')
            self.after_bold = True
            return
        elif tag in ('i', 'em'):
            self.emit('*')
        elif tag == 'code':
            self.emit('`')
        elif tag == 'a' and self.link is not None:
            self.emit(f']({self.link})')
            self.link = None
            if self.stack and self.stack[-1][0] == 'nav':
                self.flush('- ')
        elif tag == 'nav':
            self.flush()
            self.lists.pop()
        elif tag == 'figcaption':
            text = re.sub(r'[ \t\n]+', ' ', self.buf).strip()
            if text:
                self.out.append(f'*{text}*')
            self.buf = ''
        elif tag in ('header', 'footer', 'section', 'main', 'figure'):
            self.flush()
        self.after_bold = False

    def handle_startendtag(self, tag, attrs):
        self.handle_starttag(tag, attrs)
        if tag not in ('br', 'img'):
            self.handle_endtag(tag)
        else:
            self.stack.pop()

    def handle_data(self, data):
        if self.skip:
            return
        if self.pre is not None:
            self.pre += data
            return
        if data.strip():
            self.after_bold = False if not data[0].isspace() else self.after_bold
        if self.code_kind and not self.in_file and not data.strip():
            return
        self.emit(data)


c = Converter()
c.feed(body)
c.flush()

note = f'*This is the Markdown version of [{os.path.basename(SRC)}]({os.path.basename(SRC)}), for reading on GitHub. Open index.html in a browser for the full layout.*'
blocks = [b for b in c.out if b.strip()]
title_index = next((i for i, b in enumerate(blocks) if b.startswith('# ')), 0)
blocks.insert(title_index + 1, note)
item = re.compile(r'^(- |\d+\. )')
text = blocks[0]
for previous, block in zip(blocks, blocks[1:]):
    text += ('\n' if item.match(previous) and item.match(block) else '\n\n') + block
text = re.sub(r'\*\*[ \t]+\*\*', ' ', text)
open(DST, 'w', encoding='utf-8').write(text.rstrip() + '\n')
print(f'{DST}: {len(text.splitlines())} lines, {svg_count} diagram(s)')
