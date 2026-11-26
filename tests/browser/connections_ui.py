import sys, subprocess, time; sys.path.insert(0,'/tmp')
from ui_test import route, ok, results, BASE
from playwright.sync_api import sync_playwright
ROOT='/home/claude/proj/ccis-connect'
def php(code): return subprocess.run(['php','-r','$_SERVER["SCRIPT_NAME"]="/x.php"; require "'+ROOT+'/inc/bootstrap.php"; '+code],capture_output=True,text=True).stdout.strip()
def sql(q): return subprocess.run(['mysql','-uroot','ccis_connect','-N','-e',q],capture_output=True,text=True).stdout.strip()
sql("DELETE FROM connections WHERE requester_id IN (SELECT id FROM users WHERE username LIKE 'tsu_%') OR addressee_id IN (SELECT id FROM users WHERE username LIKE 'tsu_%')")
ids={}
for n in ('tsu_a','tsu_b'):
    ids[n]=int(php(f'q("DELETE FROM users WHERE username=?",["{n}"]); q("INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,status,department,position) VALUES(?,?,?,?,?,?,?,?,?,?)",["T-{n}","Ui","{n}","{n}@ccis.edu.ph","{n}",password_hash("Campus@123",PASSWORD_DEFAULT),"faculty","active","CCIS","Instructor"]); $id=(int)db()->lastInsertId(); ensure_totp_row($id); enable_totp($id); echo $id;'))
def code(n):
    sql(f"UPDATE faculty_totp SET last_used_step=NULL WHERE user_id={ids[n]}")
    return php(f'$s=twofa_decrypt_secret(totp_row({ids[n]})["secret_encrypted"],{ids[n]}); echo totp_lib()->setSecret($s)->code(floor(time()/30)*30);')
def login(b,n):
    ctx=b.new_context(viewport={"width":1280,"height":900}); pg=ctx.new_page(); pg.route("**/*",route)
    pg.goto(BASE+"/auth/login.php"); pg.fill("input[name=login]",n); pg.fill("input[name=password]","Campus@123"); pg.click("button[type=submit], button.go"); pg.wait_for_load_state()
    pg.fill("input[name=code]",code(n)); pg.click("button[type=submit], button.go"); pg.wait_for_load_state(); return ctx,pg
with sync_playwright() as p:
    b=p.chromium.launch()
    ca,A=login(b,'tsu_a'); cb,Bp=login(b,'tsu_b')
    ok("both faculty signed in via 2FA", '/feed.php' in A.url and '/feed.php' in Bp.url, (A.url,Bp.url))
    A.goto(BASE+"/directory.php?q=tsu_b"); A.wait_for_load_state("networkidle")
    A.screenshot(path="/tmp/shots/conn_dir_a.png")
    card=A.locator(".fcard, .pcard, article, .card").filter(has_text="tsu_b").first
    A.click("form:has(input[value=connect][name=act]) >> nth=0") if False else None
    btn=A.locator("main form:has(input[name=act][value=connect]) button").first
    print("connect buttons in main:",A.locator("main form:has(input[name=act][value=connect]) button").count())
    btn.click(); A.wait_for_load_state("networkidle")
    flash=A.locator(".alert, .toast").first.inner_text() if A.locator(".alert, .toast").count() else ''
    ok("Connect click -> success message shown", 'sent' in flash.lower(), flash)
    ok("DB has one pending row A->B", sql(f"SELECT status FROM connections WHERE requester_id={ids['tsu_a']} AND addressee_id={ids['tsu_b']}")=='pending')
    ok("A now sees Request sent, not Connect", A.locator("main").inner_text().count('Request sent')>=1)
    Bp.goto(BASE+"/directory.php?view=invites"); Bp.wait_for_load_state("networkidle")
    Bp.screenshot(path="/tmp/shots/conn_invites_b.png")
    ok("B sees the invitation with Accept", Bp.locator("main form:has(input[name=act][value=accept]) button").count()==1)
    Bp.locator("main form:has(input[name=act][value=accept]) button").first.click(); Bp.wait_for_load_state("networkidle")
    ok("Accept -> accepted in DB", sql(f"SELECT status FROM connections WHERE requester_id={ids['tsu_a']} AND addressee_id={ids['tsu_b']}")=='accepted')
    Bp.goto(BASE+"/directory.php?view=connections"); A.goto(BASE+"/directory.php?view=connections")
    ok("B's Connections shows A", 'tsu_a' in Bp.locator("main").inner_text())
    ok("A's Connections shows B", 'tsu_b' in A.locator("main").inner_text())
    A.goto(BASE+f"/profile.php?id={ids['tsu_b']}"); A.screenshot(path="/tmp/shots/conn_profile_a.png")
    ok("A's view of B's profile says Connected", 'Connected' in A.locator(".act, main").first.inner_text())
    # remove through the confirmation modal
    A.goto(BASE+"/directory.php?view=connections")
    A.locator("main form:has(input[name=act][value=remove]) button").first.click(); A.wait_for_timeout(500)
    A.screenshot(path="/tmp/shots/conn_remove_modal.png")
    modal=A.locator(".modal.show")
    ok("Remove asks for confirmation (modal)", modal.count()>=1, A.url)
    if modal.count():
        with A.expect_navigation(): modal.locator("button:has-text('Remove')").last.click()
        A.wait_for_load_state("networkidle")
    ok("Removed for both sides", sql(f"SELECT COUNT(*) FROM connections WHERE (requester_id={ids['tsu_a']} AND addressee_id={ids['tsu_b']}) OR (requester_id={ids['tsu_b']} AND addressee_id={ids['tsu_a']})")=='0')
    # rail "People you may know" connect button
    A.goto(BASE+"/feed.php"); A.wait_for_load_state("networkidle")
    rail=A.locator("aside.rail form:has(input[name=act][value=connect]) button")
    print("rail connect buttons:",rail.count())
    if rail.count():
        rail.first.click(); A.wait_for_load_state("networkidle")
        ok("rail Connect works and returns to the feed", '/feed.php' in A.url and sql(f"SELECT COUNT(*) FROM connections WHERE requester_id={ids['tsu_a']}")>='1', A.url)
    b.close()
sql("DELETE FROM connections WHERE requester_id IN (SELECT id FROM users WHERE username LIKE 'tsu_%') OR addressee_id IN (SELECT id FROM users WHERE username LIKE 'tsu_%')")
php('foreach(["notifications","faculty_totp","faculty_backup_codes","remember_tokens","user_sessions"] as $t){ q("DELETE FROM $t WHERE user_id IN (SELECT id FROM users WHERE username LIKE \'tsu_%\')"); } q("DELETE FROM activity_logs WHERE user_id IN (SELECT id FROM users WHERE username LIKE \'tsu_%\')"); q("DELETE FROM users WHERE username LIKE \'tsu_%\'");')
passed=sum(1 for r in results if r[1]); print(f"\n{passed} passed, {len(results)-passed} failed")
