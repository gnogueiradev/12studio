// Converte docs/paginas-legais-rascunho.md em HTML pronto a colar no editor da montra.
// Uso: node legal-to-html.mjs <rascunho.md> <saida.json> <saida.html>
import { readFileSync, writeFileSync } from 'node:fs';

const [src, outJson, outHtml] = process.argv.slice(2);
const md = readFileSync(src, 'utf8').replace(/\r\n/g, '\n');

const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const inline = (s) =>
    esc(s)
        .replace(/`([^`]+)`/g, '$1')
        .replace(/\[([^\]]+)\]\(([^)]+)\)/g, '<a href="$2">$1</a>')
        .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
        .replace(/(^|[^*])\*([^*]+)\*/g, '$1<em>$2</em>');

function body(text) {
    const lines = text.replace(/<!--[\s\S]*?-->/g, '').split('\n');
    const out = [];
    let para = [];
    let list = null; // {tag, items: []}
    const flushPara = () => {
        if (para.length) out.push(`<p>${inline(para.join(' '))}</p>`);
        para = [];
    };
    const flushList = () => {
        if (list) out.push(`<${list.tag}>${list.items.map((i) => `<li><p>${inline(i)}</p></li>`).join('')}</${list.tag}>`);
        list = null;
    };
    for (const raw of lines) {
        const line = raw.trimEnd();
        let m;
        if (!line.trim()) { flushPara(); flushList(); continue; }
        if ((m = line.match(/^###\s+(.*)/))) { flushPara(); flushList(); out.push(`<h2>${inline(m[1])}</h2>`); continue; }
        if ((m = line.match(/^-\s+(.*)/)) || (m = line.match(/^\d+\.\s+(.*)/))) {
            flushPara();
            const tag = /^-/.test(line) ? 'ul' : 'ol';
            if (list && list.tag !== tag) flushList();
            list ??= { tag, items: [] };
            list.items.push(m[1]);
            continue;
        }
        if (list && /^\s+/.test(raw)) { list.items[list.items.length - 1] += ' ' + line.trim(); continue; }
        flushList();
        para.push(line.trim());
    }
    flushPara(); flushList();
    return out.join('\n');
}

const pages = {};
const sections = md.split(/^## /m).slice(1);
for (const sec of sections) {
    const m = sec.match(/^\/(termos|privacidade|envios-e-devolucoes)\s+—\s+(.*)\n/);
    if (!m) continue;
    const rest = sec.slice(m[0].length).replace(/\n---\s*$/, '');
    const intro = rest.match(/\*\*Introdução:\*\*\s*(.*)/);
    const after = rest.slice(rest.indexOf(intro[0]) + intro[0].length);
    pages[m[1]] = { title: m[2].trim(), subtitle: intro[1].trim(), body: body(after) };
}

writeFileSync(outJson, JSON.stringify(pages, null, 2));

const card = (key, p) => `
<section>
  <h1>${esc(p.title)} <small>/${key}</small></h1>
  <h3>1. Destaque principal → campo “Texto”</h3>
  <div class="box plain" id="${key}-sub">${esc(p.subtitle)}</div>
  <button data-target="${key}-sub" data-plain>Copiar texto do destaque</button>
  <h3>2. Bloco de texto → campo “Texto”</h3>
  <div class="box rich" id="${key}-body">${p.body}</div>
  <button data-target="${key}-body">Copiar bloco de texto</button>
</section>`;

writeFileSync(outHtml, `<!doctype html>
<html lang="pt"><head><meta charset="utf-8"><title>Páginas legais — para colar no editor</title>
<style>
body{font:16px/1.55 system-ui,sans-serif;max-width:860px;margin:2rem auto;padding:0 1rem;color:#1a1a1a}
section{border-top:2px solid #ddd;padding:1.5rem 0}
h1 small{font-weight:400;color:#666;font-size:.6em}
h3{margin:1.2rem 0 .4rem;color:#444}
.box{border:1px solid #ccc;border-radius:8px;padding:.8rem 1rem;background:#fafafa}
.rich h2{font-size:1.2rem;margin:1.2rem 0 .3rem}
button{margin-top:.5rem;padding:.45rem .9rem;border-radius:6px;border:1px solid #333;background:#111;color:#fff;cursor:pointer}
button.ok{background:#1b7a35;border-color:#1b7a35}
.how{background:#fff8e1;border:1px solid #f0d27a;border-radius:8px;padding:.8rem 1rem}
</style></head><body>
<div class="how"><strong>Como usar:</strong> no editor da montra abre cada página, carrega em “Copiar…” aqui e cola (Ctrl+V) no campo indicado. Guarda o rascunho, mas não publiques ainda: as traduções entram a seguir pelo MCP.</div>
${Object.entries(pages).map(([k, p]) => card(k, p)).join('\n')}
<script>
document.querySelectorAll('button[data-target]').forEach(b => b.addEventListener('click', async () => {
  const el = document.getElementById(b.dataset.target);
  const items = b.hasAttribute('data-plain')
    ? { 'text/plain': new Blob([el.innerText], { type: 'text/plain' }) }
    : { 'text/html': new Blob([el.innerHTML], { type: 'text/html' }), 'text/plain': new Blob([el.innerText], { type: 'text/plain' }) };
  await navigator.clipboard.write([new ClipboardItem(items)]);
  const t = b.textContent; b.textContent = 'Copiado ✓'; b.classList.add('ok');
  setTimeout(() => { b.textContent = t; b.classList.remove('ok'); }, 1500);
}));
</script>
</body></html>
`);
console.log(Object.fromEntries(Object.entries(pages).map(([k, p]) => [k, { subtitle: p.subtitle, bodyChars: p.body.length }])));
