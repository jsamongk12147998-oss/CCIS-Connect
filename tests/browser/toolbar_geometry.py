import json, sys, re
from playwright.sync_api import sync_playwright
BASE="http://127.0.0.1:8088"
CDN="/tmp/cdn/node_modules"
def route(r):
    u=r.request.url
    if "bootstrap.min.css" in u: return r.fulfill(path=f"{CDN}/bootstrap/dist/css/bootstrap.min.css",content_type="text/css")
    if "bootstrap.bundle.min.js" in u: return r.fulfill(path=f"{CDN}/bootstrap/dist/js/bootstrap.bundle.min.js",content_type="application/javascript")
    if "font-awesome" in u and u.endswith("all.min.css"):
        css=open(f"{CDN}/@fortawesome/fontawesome-free/css/all.min.css").read().replace("../webfonts/","https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/webfonts/")
        return r.fulfill(body=css,content_type="text/css")
    if "font-awesome" in u and "/webfonts/" in u:
        f=u.split("/webfonts/")[1].split("?")[0]
        return r.fulfill(path=f"{CDN}/@fortawesome/fontawesome-free/webfonts/{f}")
    if "fonts.googleapis" in u or "fonts.gstatic" in u: return r.fulfill(body="",content_type="text/css")
    return r.continue_()
results=[]
def ok(name,cond,extra=""):
    results.append((name,bool(cond),extra)); print(("  ok   " if cond else "  FAIL ")+name+(" "+str(extra) if (extra and not cond) else ""))
def login(ctx):
    pg=ctx.new_page(); pg.route("**/*",route)
    pg.goto(BASE+"/auth/login.php"); pg.fill("input[name=login]","admin"); pg.fill("input[name=password]","Admin@12345"); pg.click("button.go, button[type=submit]")
    pg.wait_for_load_state(); return pg
def measure(pg):
    return pg.evaluate("""()=>{
      const r=s=>{const e=document.querySelector(s); if(!e) return null; const cs=getComputedStyle(e); if(cs.display==='none'||e.offsetParent===null&&cs.position!=='fixed') return null; const b=e.getBoundingClientRect(); return {x:b.x,y:b.y,w:b.width,h:b.height,cy:b.y+b.height/2,r:b.right}};
      return {tb:r('#topbar'),search:r('#gsearch'),create:r('.tb-cta'),bell:r('#nbtn'),acct:r('#abtn'),tg:r('#tg'),tgm:r('#tgm'),sopen:r('#gsopen'),
        ico:r('.gs-ico'),inp:r('#gsq'),badge:r('#ncount'),
        overflow:document.documentElement.scrollWidth-document.documentElement.clientWidth,vw:innerWidth}}""")
def main():
  with sync_playwright() as p:
      b=p.chromium.launch()
      ctx=b.new_context(viewport={"width":1440,"height":900}); pg=login(ctx)
      pg.goto(BASE+"/feed.php"); pg.wait_for_load_state("networkidle")
      # make sure bell has an unread badge to test badge alignment
      print("== Toolbar geometry at each viewport")
      for w,h in [(1440,900),(1280,800),(1024,768),(768,1024),(390,844),(320,640)]:
          pg.set_viewport_size({"width":w,"height":h}); pg.wait_for_timeout(250)
          m=measure(pg); pg.screenshot(path=f"/tmp/shots/toolbar_{w}.png",clip={"x":0,"y":0,"width":w,"height":120})
          ids=[k for k in ("tg","tgm","search","sopen","create","bell","acct") if m[k]]
          cys=[round(m[k]["cy"],1) for k in ids]
          ok(f"{w}px: visible controls share one vertical centerline {dict(zip(ids,cys))}", max(cys)-min(cys)<=0.6, cys)
          ok(f"{w}px: no horizontal page overflow", m["overflow"]<=0, m["overflow"])
          ok(f"{w}px: toolbar controls inside viewport", all(m[k]["r"]<=w+0.5 and m[k]["x"]>=-0.5 for k in ids), {k:(round(m[k]['x']),round(m[k]['r'])) for k in ids})
          if w>=768:
              ok(f"{w}px: search height 40-44px (is {m['search']['h']})", 40<=m["search"]["h"]<=44)
              ok(f"{w}px: search icon vertically centered in field", abs(m["ico"]["cy"]-m["search"]["cy"])<=0.6, (m["ico"]["cy"],m["search"]["cy"]))
          sizes={k:(round(m[k]["w"]),round(m[k]["h"])) for k in ("bell","acct") if m[k]}
          ok(f"{w}px: icon buttons equal size {sizes}", len(set(sizes.values()))==1)
          if m["create"]: ok(f"{w}px: Create height equals search/icon height ({m['create']['h']})", abs(m["create"]["h"]-m["bell"]["h"])<=0.6)
      b.close()
  passed=sum(1 for r in results if r[1]); print(f"\n{passed} passed, {len(results)-passed} failed")

if __name__=='__main__': main()
