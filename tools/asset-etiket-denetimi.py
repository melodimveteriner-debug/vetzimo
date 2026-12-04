# Sürüm etiketi (?v=) değişmeden içeriği değişen dosyaları bulur: python3 tools/asset-etiket-denetimi.py [bump]
import re,subprocess,os,glob,sys
os.chdir('/home/user/site/public_html/public')
pat=re.compile(r"([A-Za-z0-9_-]+\.(?:js|css|json|webmanifest))\?v=([A-Za-z0-9._-]+)")
srcs=glob.glob('*.html')+glob.glob('*.js')+glob.glob('*.php')+glob.glob('../src/*.php')
seen={}
def ct(c): return int(subprocess.run(['git','show','-s','--format=%ct',c],capture_output=True,text=True).stdout.strip() or 0)
for s in srcs:
    try: lines=open(s,encoding='utf-8',errors='ignore').read().split('\n')
    except: continue
    hits=[(i+1,m.group(1),m.group(2)) for i,l in enumerate(lines) for m in pat.finditer(l)]
    if not hits: continue
    bl=subprocess.run(['git','blame','--line-porcelain',s],capture_output=True,text=True).stdout
    lc={}; cur=None
    for l in bl.split('\n'):
        m=re.match(r'^([0-9a-f]{40}) \d+ (\d+)',l)
        if m: cur=(m.group(1),int(m.group(2)))
        elif l.startswith('committer-time ') and cur: lc[cur[1]]=int(l.split()[1])
    for ln,f,v in hits:
        if not os.path.exists(f) or f==s: continue
        t=lc.get(ln,0)
        if t==0: continue  # kaydedilmemiş satır
        dirty=subprocess.run(['git','diff','--quiet','HEAD','--',f]).returncode!=0
        last=10**12 if dirty else int(subprocess.run(['git','log','-1','--format=%ct','--',f],capture_output=True,text=True).stdout.strip() or 0)
        if last>t: seen[(f,v)]=seen.get((f,v),[])+[s]
import json
out=[[f,v,sorted(set(ss))] for (f,v),ss in sorted(seen.items())]
for f,v,ss in out: print(f"ESKİ: {f}?v={v}  <- {', '.join(ss)}")
if len(sys.argv)>1:
    # etiketi yükselt: ...-rNN -> rNN+1 ; sayı -> sayı+1 ; aksi halde -b ekle
    for f,v,ss in out:
        m=re.match(r'^(.*?)(\d+)$',v); nv=(m.group(1)+str(int(m.group(2))+1)) if m else v+'b'
        for s2 in ss:
            t=open(s2,encoding='utf-8').read(); open(s2,'w',encoding='utf-8').write(t.replace(f+'?v='+v, f+'?v='+nv))
        print('  ->',f+'?v='+nv)
