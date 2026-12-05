#!/usr/bin/env node
// APIShield design-token contrast + colour-vision check and tokens.css generator.
// Usage: node docs/design/contrast-check.mjs            -> prints failures + CVD summary
//        node docs/design/contrast-check.mjs --write    -> also regenerates tokens.css and tables in $TMPDIR
// WCAG 2.x relative luminance / contrast ratio; OKLab (Ottosson); CVD simulation: Machado et al. 2009, severity 1.0.
import fs from 'fs'; import os from 'os'; import path from 'path';
const themes = {
  light: {
    background:'#F8F9FA', 'surface-1':'#FFFFFF', 'surface-2':'#F1F3F5', 'surface-3':'#E8EBEF',
    foreground:'#0E1116', 'text-muted':'#545D69', 'text-subtle':'#5F6874',
    border:'#E1E4E8', 'border-strong':'#C6CBD2', input:'#737B86',
    primary:'#0E7369', 'primary-foreground':'#FFFFFF', 'primary-hover':'#0B5F57', 'primary-subtle':'#E6F4F2', 'primary-text':'#0B655D',
    secondary:'#EDEFF2', 'secondary-foreground':'#1A1F27',
    accent:'#ECEFF2', 'accent-foreground':'#0E1116',
    muted:'#F1F3F5', 'muted-foreground':'#545D69',
    ring:'#0E7369',
    success:'#157A3B', 'success-subtle':'#E8F6EC', 'success-foreground':'#FFFFFF',
    warning:'#A34E0A', 'warning-subtle':'#FDF3E2', 'warning-foreground':'#FFFFFF',
    danger:'#C0262D', 'danger-subtle':'#FCECEC', 'danger-foreground':'#FFFFFF',
    info:'#2457C5', 'info-subtle':'#EAF0FC', 'info-foreground':'#FFFFFF',
    'method-get':'#2457C5','method-post':'#157A3B','method-put':'#A34E0A','method-patch':'#6E42C1','method-patch-subtle':'#F2EEFB','method-delete':'#C0262D','method-other':'#545D69',
    'chart-1':'#0F8A7E','chart-2':'#3456C8','chart-3':'#C4740E','chart-4':'#A0449E','chart-5':'#374151',
    'seq-1':'#D3EEEA','seq-2':'#93D3CA','seq-3':'#4FB0A4','seq-4':'#16857A','seq-5':'#0B524B',
  },
  dark: {
    background:'#0B0D10', 'surface-1':'#111419', 'surface-2':'#171B21', 'surface-3':'#1F242B',
    foreground:'#E7E9EC', 'text-muted':'#9BA3AE', 'text-subtle':'#8A929D',
    border:'#262B33', 'border-strong':'#363D47', input:'#6B7480',
    primary:'#3CC9B6', 'primary-foreground':'#04211D', 'primary-hover':'#5DD6C5', 'primary-subtle':'#0F2A27', 'primary-text':'#5ED3C2',
    secondary:'#1F242B', 'secondary-foreground':'#E7E9EC',
    accent:'#1F242B', 'accent-foreground':'#E7E9EC',
    muted:'#171B21', 'muted-foreground':'#9BA3AE',
    ring:'#3CC9B6',
    success:'#4CC97A', 'success-subtle':'#10261A', 'success-foreground':'#04210F',
    warning:'#F0B23E', 'warning-subtle':'#2B2010', 'warning-foreground':'#2A1A02',
    danger:'#F2777A', 'danger-subtle':'#2E1517', 'danger-foreground':'#2A0608',
    info:'#6E9EF5', 'info-subtle':'#121D33', 'info-foreground':'#061433',
    'method-get':'#6E9EF5','method-post':'#4CC97A','method-put':'#F0B23E','method-patch':'#B596F5','method-patch-subtle':'#1E1A2E','method-delete':'#F2777A','method-other':'#9BA3AE',
    'chart-1':'#3CC9B6','chart-2':'#5C86F0','chart-3':'#E8A23A','chart-4':'#D9B8FA','chart-5':'#6B7480',
    'seq-1':'#12332F','seq-2':'#13594F','seq-3':'#18867A','seq-4':'#3CC9B6','seq-5':'#A6EDE2',
  }
};
const hex2rgb=h=>[1,3,5].map(i=>parseInt(h.slice(i,i+2),16)/255);
const lin=c=>c<=0.04045?c/12.92:((c+0.055)/1.055)**2.4;
const L=h=>{const [r,g,b]=hex2rgb(h).map(lin);return 0.2126*r+0.7152*g+0.0722*b;};
const cr=(a,b)=>{const x=L(a),y=L(b);return (Math.max(x,y)+0.05)/(Math.min(x,y)+0.05);};
const oklab=([r,g,b])=>{const l=Math.cbrt(0.4122214708*r+0.5363325363*g+0.0514459929*b),m=Math.cbrt(0.2119034982*r+0.6806995451*g+0.1073969566*b),s=Math.cbrt(0.0883024619*r+0.2817188376*g+0.6299787005*b);
 return [0.2104542553*l+0.7936177850*m-0.0040720468*s,1.9779984951*l-2.4285922050*m+0.4505937099*s,0.0259040371*l+0.7827717662*m-0.8086757660*s];};
const oklch=h=>{const [Lk,a,b]=oklab(hex2rgb(h).map(lin));const C=Math.hypot(a,b);let H=Math.atan2(b,a)*180/Math.PI;if(H<0)H+=360;return `oklch(${(Lk*100).toFixed(1)}% ${C.toFixed(3)} ${C<0.002?0:H.toFixed(1)})`;};
// Machado 2009 severity 1.0
const M={protan:[[0.152286,1.052583,-0.204868],[0.114503,0.786281,0.099216],[-0.003882,-0.048116,1.051998]],
deutan:[[0.367322,0.860646,-0.227968],[0.280085,0.672501,0.047413],[-0.011820,0.042940,0.968881]],
tritan:[[1.255528,-0.076749,-0.178779],[-0.078411,0.930809,0.147602],[0.004733,0.691367,0.303900]]};
const sim=(h,t)=>{const c=hex2rgb(h).map(lin);if(!t)return c;return M[t].map(r=>Math.min(1,Math.max(0,r[0]*c[0]+r[1]*c[1]+r[2]*c[2])));};
const dE=(a,b,t)=>{const x=oklab(sim(a,t)),y=oklab(sim(b,t));return Math.hypot(x[0]-y[0],x[1]-y[1],x[2]-y[2])*100;};
const out={};
for(const [name,t] of Object.entries(themes)){
 const rows=[];const add=(fg,bg,kind)=>{const r=cr(t[fg],t[bg]);const need=kind==='text'?4.5:3;rows.push({fg,bg,kind,ratio:r.toFixed(2),pass:r>=need,aaa:r>=7});};
 const bgs=['background','surface-1','surface-2','surface-3'];
 for(const fg of ['foreground','text-muted','text-subtle','primary-text','success','warning','danger','info','method-get','method-post','method-put','method-patch','method-delete','method-other']) for(const bg of bgs) add(fg,bg,'text');
 for(const s of ['success','warning','danger','info']) { add(s,s+'-subtle','text'); add(s+'-foreground',s,'text'); }
 add('primary-text','primary-subtle','text'); add('primary-foreground','primary','text'); add('primary-foreground','primary-hover','text');
 add('secondary-foreground','secondary','text'); add('accent-foreground','accent','text'); add('muted-foreground','muted','text');
 add('text-muted','accent','text');
 for(const m of ['get','post','put','patch','delete']){const sub={get:'info',post:'success',put:'warning',patch:'method-patch',delete:'danger'}[m]; add('method-'+m, sub+'-subtle','text');}
 for(const bg of bgs){ add('input',bg,'ui'); add('ring',bg,'ui'); add('border-strong',bg,'decor'); add('border',bg,'decor');}
 for(let i=1;i<=5;i++) for(const bg of ['background','surface-1']) add('chart-'+i,bg,'ui');
 for(let i=1;i<=5;i++) add('seq-'+i,'surface-1','decor');
 // categorical distinguishability
 const cats=[1,2,3,4,5].map(i=>'chart-'+i);const cvd=[];
 for(const v of [null,'protan','deutan','tritan']){let min=1e9,pair='';for(let i=0;i<5;i++)for(let j=i+1;j<5;j++){const d=dE(t[cats[i]],t[cats[j]],v);if(d<min){min=d;pair=cats[i]+'/'+cats[j];}}cvd.push({vision:v||'normal',minDeltaE_OK:min.toFixed(1),pair});}
 const seq=[];for(let i=1;i<5;i++)seq.push({pair:`seq-${i}/seq-${i+1}`,dE:dE(t['seq-'+i],t['seq-'+(i+1)]).toFixed(1),L:[oklch(t['seq-'+i]),oklch(t['seq-'+(i+1)])]});
 const tok=Object.fromEntries(Object.entries(t).map(([k,v])=>[k,{hex:v,oklch:oklch(v)}]));
 out[name]={rows,cvd,seq,tok};
}
const fails=[];for(const [n,o] of Object.entries(out)) for(const r of o.rows) if(!r.pass && r.kind!=='decor') fails.push(n+': '+r.fg+' on '+r.bg+' = '+r.ratio+' ('+r.kind+')');
console.log('FAILS:\n'+fails.join('\n'));
for(const [n,o] of Object.entries(out)){console.log(n,'CVD',JSON.stringify(o.cvd));console.log(n,'SEQ',o.seq.map(s=>s.pair+' '+s.dE).join(', '));}
const W=process.argv.includes('--write');const OUT=path.join(os.tmpdir(),'apishield-design');if(W)fs.mkdirSync(OUT,{recursive:true});
if(W){
const R=out;
// shadcn aliases -> APIShield source token
const alias={card:'surface-1','card-foreground':'foreground',popover:'surface-1','popover-foreground':'foreground',
 destructive:'danger','destructive-foreground':'danger-foreground',
 sidebar:{light:'surface-2',dark:'surface-1'},'sidebar-foreground':'foreground','sidebar-primary':'primary','sidebar-primary-foreground':'primary-foreground',
 'sidebar-accent':'surface-3','sidebar-accent-foreground':'foreground','sidebar-border':'border','sidebar-ring':'ring'};
const order=['background','foreground','surface-1','surface-2','surface-3','text-muted','text-subtle','border','border-strong','input','ring',
 'primary','primary-foreground','primary-hover','primary-subtle','primary-text','secondary','secondary-foreground','accent','accent-foreground','muted','muted-foreground',
 'success','success-foreground','success-subtle','warning','warning-foreground','warning-subtle','danger','danger-foreground','danger-subtle','info','info-foreground','info-subtle',
 'method-get','method-post','method-put','method-patch','method-patch-subtle','method-delete','method-other',
 'chart-1','chart-2','chart-3','chart-4','chart-5','seq-1','seq-2','seq-3','seq-4','seq-5'];
const block=(th)=>{let s='';for(const k of order){s+=`  --${k}: ${R[th].tok[k].oklch}; /* ${themes[th][k]} */\n`;}
 s+='\n  /* shadcn/ui aliases */\n';for(const [k,v] of Object.entries(alias)){const src=typeof v==='string'?v:v[th];s+=`  --${k}: var(--${src});\n`;}return s;};
const themeMap=[...order,...Object.keys(alias)].map(k=>`  --color-${k}: var(--${k});`).join('\n');
const css=`/*
 * APIShield design tokens (Phase 0 draft)
 * Source of truth: docs/design/DESIGN_SYSTEM.md. Values generated from docs/design/contrast-check.mjs;
 * edit the script's token table and regenerate rather than hand-editing values here.
 * Colors are oklch() with the sRGB hex in a trailing comment (hex was the design input; oklch is the
 * rounded conversion — the hex is authoritative for contrast numbers).
 *
 * Usage in apps/dashboard/src/app/globals.css (Tailwind CSS v4):
 *   @import "tailwindcss";
 *   <paste this file below>
 * Fonts: load Geist via the \`geist\` npm package (geist/font/sans + geist/font/mono), which sets
 * --font-geist-sans / --font-geist-mono on <html>. Dark mode: toggle the \`dark\` class on <html>.
 */

@custom-variant dark (&:where(.dark, .dark *));

:root {
  color-scheme: light;
  --radius: 0.375rem; /* 6px base; sm 2px, md 4px, lg 6px, xl 10px */

${block('light')}
  /* Elevation (light): shadows are subtle and only for floating layers */
  --elevation-xs: 0 1px 0 0 rgb(14 17 22 / 0.04);
  --elevation-popover: 0 4px 12px -2px rgb(14 17 22 / 0.10), 0 2px 4px -2px rgb(14 17 22 / 0.06);
  --elevation-overlay: 0 16px 40px -8px rgb(14 17 22 / 0.18);
  --overlay: rgb(14 17 22 / 0.40);

  /* Motion */
  --duration-instant: 80ms;
  --duration-fast: 120ms;
  --duration-base: 180ms;
  --duration-slow: 240ms;
  --motion-ease-standard: cubic-bezier(0.2, 0, 0, 1);
  --motion-ease-exit: cubic-bezier(0.4, 0, 1, 1);

  /* Layout */
  --sidebar-width: 232px;
  --sidebar-width-collapsed: 56px;
  --topbar-height: 48px;
  --drawer-width: 560px;
  --row-height-compact: 32px;
  --row-height-default: 40px;
}

.dark {
  color-scheme: dark;

${block('dark')}
  /* Elevation (dark): rely on surface steps + borders; shadows are darker and rarely visible */
  --elevation-xs: 0 1px 0 0 rgb(0 0 0 / 0.30);
  --elevation-popover: 0 4px 12px -2px rgb(0 0 0 / 0.50), 0 0 0 1px var(--border-strong);
  --elevation-overlay: 0 16px 40px -8px rgb(0 0 0 / 0.60), 0 0 0 1px var(--border-strong);
  --overlay: rgb(0 0 0 / 0.60);
}

@media (prefers-reduced-motion: reduce) {
  :root {
    --duration-instant: 0ms;
    --duration-fast: 0ms;
    --duration-base: 0ms;
    --duration-slow: 0ms;
  }
  *, *::before, *::after {
    animation-duration: 0.01ms !important;
    animation-iteration-count: 1 !important;
    transition-duration: 0.01ms !important;
    scroll-behavior: auto !important;
  }
}

@theme inline {
${themeMap}

  --font-sans: var(--font-geist-sans), ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
  --font-mono: var(--font-geist-mono), ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, "Liberation Mono", monospace;

  /* Extra dense sizes; Tailwind defaults (xs 12, sm 14, base 16, lg 18, xl 20, 2xl 24) are kept */
  --text-2xs: 0.6875rem;
  --text-2xs--line-height: 1rem;
  --text-dense: 0.8125rem;
  --text-dense--line-height: 1.25rem;

  --radius-sm: calc(var(--radius) - 4px);
  --radius-md: calc(var(--radius) - 2px);
  --radius-lg: var(--radius);
  --radius-xl: calc(var(--radius) + 4px);

  --shadow-xs: var(--elevation-xs);
  --shadow-popover: var(--elevation-popover);
  --shadow-overlay: var(--elevation-overlay);

  --ease-standard: var(--motion-ease-standard);
  --ease-exit: var(--motion-ease-exit);
}

@layer base {
  * { border-color: var(--border); }
  html { font-feature-settings: "cv11", "ss01"; }
  body {
    background-color: var(--background);
    color: var(--foreground);
    font-family: var(--font-sans);
    -webkit-font-smoothing: antialiased;
  }
  /* Numbers in tables, KPIs, timestamps and charts align */
  table, .tabular, time, [data-numeric] { font-variant-numeric: tabular-nums; }
  code, kbd, samp, pre, .font-mono { font-variant-ligatures: none; }
  :focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
  }
}
`;
fs.writeFileSync(path.join(path.dirname(new URL(import.meta.url).pathname),'tokens.css'),css);
// markdown tables
let md='';
for(const th of ['light','dark']){
 md+=`\n#### ${th==='light'?'Light':'Dark'} theme tokens\n\n| Token | Hex | OKLCH |\n|---|---|---|\n`;
 for(const k of order) md+=`| \`--${k}\` | \`${themes[th][k]}\` | \`${R[th].tok[k].oklch}\` |\n`;
}
fs.writeFileSync(path.join(OUT,'tables-tokens.md'),md);
let c='';
for(const th of ['light','dark']){
 c+=`\n#### ${th==='light'?'Light':'Dark'} theme\n\n| Foreground | Background | Kind | Ratio | Required | Result |\n|---|---|---|---|---|---|\n`;
 for(const r of R[th].rows){const need=r.kind==='text'?'4.5:1':r.kind==='ui'?'3:1':'n/a (decorative)';const res=r.kind==='decor'?'info only':(r.pass?(r.aaa&&r.kind==='text'?'AA (AAA)':'AA'):'**FAIL**');c+=`| \`${r.fg}\` | \`${r.bg}\` | ${r.kind} | ${r.ratio}:1 | ${need} | ${res} |\n`;}
}
fs.writeFileSync(path.join(OUT,'tables-contrast.md'),c);
let v='';for(const th of ['light','dark']){v+=`\n**${th}** — categorical min pairwise ΔE (OKLab ×100):\n\n| Vision | Min ΔE | Closest pair |\n|---|---|---|\n`;for(const x of R[th].cvd)v+=`| ${x.vision} | ${x.minDeltaE_OK} | ${x.pair} |\n`;v+=`\nSequential adjacent-step ΔE: ${R[th].seq.map(s=>s.pair+' = '+s.dE).join('; ')}\n`;}
fs.writeFileSync(path.join(OUT,'tables-cvd.md'),v);
console.log('wrote tokens.css and tables to '+OUT);}
if(fails.length) process.exitCode=1;
