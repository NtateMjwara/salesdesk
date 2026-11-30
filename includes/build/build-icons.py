#!/usr/bin/env python3
"""
SalesDesk: build the self-hosted icon set (buyer experience phase 1, mobile speed).

Every page used to load Font Awesome's whole kit from cdnjs: about 100 KB of CSS plus up to three fonts
(about 300 KB) for roughly 200 icons. This script scans the code for the icons it actually uses and writes:

    assets/css/icons.css                         Font Awesome's core rules + only the icons in use
    assets/fonts/icons/fa-solid-900.<hash>.woff2   the solid font, cut down to those icons
    assets/fonts/icons/fa-regular-400.<hash>.woff2 the regular (outline) font, cut down
    assets/fonts/icons/fa-brands-400.<hash>.woff2  the brand font, cut down

The fonts are named by their content, because the server caches font files for a year.

Run it after adding an icon that's new to the site (a new fa-… name), then upload the four files above:
    pip install fonttools brotli
    npm pack @fortawesome/fontawesome-free@6.5.0 && tar xzf fortawesome-fontawesome-free-6.5.0.tgz
    python3 includes/build/build-icons.py path/to/package          (the folder with css/ and webfonts/)
    python3 includes/build/build-icons.py path/to/package --check  (only report icons missing from the set)

Icons are found by their class names (fa-…) in .php, .js and .css files. An icon name built at run time from
pieces ("fa-" . $name) can't be seen: write icon names out in full.
"""
import hashlib
import os
import re
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..'))
SKIP_DIRS = {'vendor', 'node_modules', '.git', 'uploads', 'logs', 'fonts'}
OUT_CSS = os.path.join(ROOT, 'assets', 'css', 'icons.css')
OUT_FONTS = os.path.join(ROOT, 'assets', 'fonts', 'icons')
# Legacy page with its own Font Awesome copy (6.0.0 from cdnjs); not part of this set.
SKIP_FILES = {os.path.join(ROOT, 'vehicle', 'index.php'), OUT_CSS}


def used_names():
    names = set()
    pat = re.compile(r'(?<![\w-])fa-[a-z0-9]+(?:-[a-z0-9]+)*')
    for base, dirs, files in os.walk(ROOT):
        dirs[:] = [d for d in dirs if d not in SKIP_DIRS]
        for f in files:
            if not f.endswith(('.php', '.js', '.css', '.html')):
                continue
            path = os.path.join(base, f)
            if path in SKIP_FILES:
                continue
            with open(path, encoding='utf-8', errors='ignore') as fh:
                names.update(pat.findall(fh.read()))
    return names


def icon_rules(css_text, pseudo):
    """{name: codepoint} from rules like `.fa-car::before { content: "\\f1b9"; }`."""
    out = {}
    for m in re.finditer(r'\.(fa-[a-z0-9-]+)' + pseudo + r'\s*\{\s*content:\s*"\\([0-9a-f]+)";\s*\}', css_text):
        out[m.group(1)] = m.group(2)
    return out


def subset(src, codepoints, dest_dir, stem):
    from fontTools import subset as fts
    opts = fts.Options()
    opts.flavor = 'woff2'
    opts.layout_features = ['*']
    opts.name_IDs = ['*']
    opts.notdef_outline = True
    font = fts.load_font(src, opts)
    sub = fts.Subsetter(opts)
    sub.populate(unicodes=[int(c, 16) for c in codepoints])
    sub.subset(font)
    tmp = os.path.join(dest_dir, stem + '.tmp')
    fts.save_font(font, tmp, opts)
    with open(tmp, 'rb') as fh:
        digest = hashlib.sha1(fh.read()).hexdigest()[:8]
    name = f'{stem}.{digest}.woff2'
    os.replace(tmp, os.path.join(dest_dir, name))
    return name


def main():
    if len(sys.argv) < 2:
        print(__doc__)
        sys.exit(1)
    pkg = sys.argv[1]
    check_only = '--check' in sys.argv
    core = open(os.path.join(pkg, 'css', 'fontawesome.css'), encoding='utf-8').read()
    brands_css = open(os.path.join(pkg, 'css', 'brands.css'), encoding='utf-8').read()

    first_icon = core.index('.fa-0::before')
    core_head, core_icons = core[:first_icon], core[first_icon:]
    solid_map = icon_rules(core_icons, '::before')
    brand_map = icon_rules(brands_css, ':before')

    names = used_names()
    icons = sorted(n for n in names if n in solid_map)
    brands = sorted(n for n in names if n in brand_map and n not in solid_map)

    if check_only:
        have = set()
        if os.path.exists(OUT_CSS):
            have = set(re.findall(r'\.(fa-[a-z0-9-]+):{1,2}before', open(OUT_CSS, encoding='utf-8').read()))
        missing = [n for n in icons + brands if n not in have]
        print('All icons in use are in the set.' if not missing else 'Missing from the set (run the build): ' + ', '.join(missing))
        sys.exit(1 if missing else 0)

    os.makedirs(OUT_FONTS, exist_ok=True)
    for f in os.listdir(OUT_FONTS):
        if f.endswith('.woff2'):
            os.remove(os.path.join(OUT_FONTS, f))

    solid_cps = sorted({solid_map[n] for n in icons})
    brand_cps = sorted({brand_map[n] for n in brands})
    fonts = {
        'solid': subset(os.path.join(pkg, 'webfonts', 'fa-solid-900.woff2'), solid_cps, OUT_FONTS, 'fa-solid-900'),
        'regular': subset(os.path.join(pkg, 'webfonts', 'fa-regular-400.woff2'), solid_cps, OUT_FONTS, 'fa-regular-400'),
        'brands': subset(os.path.join(pkg, 'webfonts', 'fa-brands-400.woff2'), brand_cps or ['f09b'], OUT_FONTS, 'fa-brands-400'),
    }

    def face(family, weight, file):
        return ("@font-face {\n  font-family: '%s';\n  font-style: normal;\n  font-weight: %d;\n  font-display: block;\n"
                "  src: url(\"../fonts/icons/%s\") format(\"woff2\"); }\n" % (family, weight, file))

    by_cp = {}
    for n in icons:
        by_cp.setdefault(solid_map[n], []).append(n)
    rules = ''.join(',\n'.join('.%s::before' % n for n in group) + ' {\n  content: "\\%s"; }\n\n' % cp
                    for cp, group in sorted(by_cp.items()))
    rules += ''.join('.%s:before {\n  content: "\\%s"; }\n\n' % (n, brand_map[n]) for n in brands)

    css = (
        "/* SalesDesk icon set: Font Awesome Free 6.5.0 (fontawesome.com, Icons CC BY 4.0, Fonts SIL OFL 1.1,\n"
        "   Code MIT), cut down to the %d icons the site uses. GENERATED by includes/build/build-icons.py:\n"
        "   don't edit by hand; run the script after adding an icon. */\n\n" % (len(icons) + len(brands))
        + core_head.split('*/', 1)[1].lstrip()
        + ":root, :host {\n  --fa-style-family-classic: 'Font Awesome 6 Free';\n"
          "  --fa-font-solid: normal 900 1em/1 'Font Awesome 6 Free';\n"
          "  --fa-font-regular: normal 400 1em/1 'Font Awesome 6 Free';\n"
          "  --fa-style-family-brands: 'Font Awesome 6 Brands';\n"
          "  --fa-font-brands: normal 400 1em/1 'Font Awesome 6 Brands'; }\n\n"
        + face('Font Awesome 6 Free', 900, fonts['solid'])
        + face('Font Awesome 6 Free', 400, fonts['regular'])
        + face('Font Awesome 6 Brands', 400, fonts['brands'])
        + "\n.fas,\n.fa-solid {\n  font-weight: 900; }\n\n.far,\n.fa-regular {\n  font-weight: 400; }\n\n"
          ".fab,\n.fa-brands {\n  font-weight: 400; }\n\n"
        + rules
    )
    with open(OUT_CSS, 'w', encoding='utf-8', newline='\n') as fh:
        fh.write(css)

    sizes = {k: os.path.getsize(os.path.join(OUT_FONTS, v)) for k, v in fonts.items()}
    print('%d icons (%d brand). icons.css %.1f KB; fonts: %s' % (
        len(icons) + len(brands), len(brands), os.path.getsize(OUT_CSS) / 1024,
        ', '.join('%s %s (%.1f KB)' % (k, fonts[k], s / 1024) for k, s in sizes.items())))
    unknown = sorted(n for n in names if n not in solid_map and n not in brand_map)
    print('fa- classes that are not icons (modifiers etc., kept in the core rules):', ' '.join(unknown))


if __name__ == '__main__':
    main()
