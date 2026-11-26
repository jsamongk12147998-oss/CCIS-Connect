import sys, subprocess; sys.path.insert(0,'/tmp')
from ui_test import route, ok, login, results, BASE
from playwright.sync_api import sync_playwright
sql=lambda q: subprocess.run(["mysql","-uroot","ccis_connect","-N","-e",q],capture_output=True,text=True).stdout.strip()
sql("INSERT INTO users(faculty_id,first_name,last_name,email,username,password,role,contact_number) VALUES('T-9','Edit','Modal','em@ccis.edu.ph','tst_em','x','faculty','09171234567')")
with sync_playwright() as p:
    b=p.chromium.launch(); ctx=b.new_context(viewport={"width":1280,"height":900}); pg=login(ctx)
    pg.goto(BASE+"/admin/faculty.php?q=Edit+Modal"); pg.wait_for_load_state("networkidle")
    pg.click("tr:has-text('Edit Modal') .dropdown-toggle, tr:has-text('Edit Modal') [data-bs-toggle=dropdown]"); pg.click("tr:has-text('Edit Modal') [data-bs-target='#em']")
    pg.wait_for_selector("#em.show"); pg.wait_for_timeout(300)
    ok("edit modal opens prefilled with stored contact, valid", pg.input_value("#e_contact")=="09171234567" and pg.evaluate("document.getElementById('e_contact').validity.valid"))
    ok("modal contact field has tel/numeric/maxlength attrs", pg.evaluate("(()=>{const i=document.getElementById('e_contact');return i.type==='tel'&&i.inputMode==='numeric'&&i.maxLength===11&&i.minLength===11})()"))
    pg.fill("#e_contact","123"); ok("invalid value shows inline message in modal", "exactly 11" in pg.inner_text("#e_contact + .invalid-feedback"))
    pg.click("#em button:has-text('Save changes')"); pg.wait_for_timeout(500)
    ok("browser blocks modal submit; DB value unchanged", sql("SELECT contact_number FROM users WHERE username='tst_em'")=="09171234567" and pg.is_visible("#em"))
    pg.screenshot(path="/tmp/shots/edit_modal_invalid.png")
    pg.fill("#e_contact","09998887777")
    with pg.expect_navigation(): pg.click("#em button:has-text('Save changes')")
    ok("valid edit saved to DB", sql("SELECT contact_number FROM users WHERE username='tst_em'")=="09998887777")
    # saved + settings + create menu quick visual/regression on mobile
    pg.set_viewport_size({"width":390,"height":844})
    for path in ["/saved.php","/notification-settings.php","/search.php?q=juan","/admin/analytics.php"]:
        pg.goto(BASE+path); pg.wait_for_load_state("networkidle")
        ok(f"390px {path}: no horizontal overflow", pg.evaluate("document.documentElement.scrollWidth-document.documentElement.clientWidth")<=0)
    pg.goto(BASE+"/notification-settings.php"); pg.screenshot(path="/tmp/shots/notif_settings_390.png")
    b.close()
sql("DELETE FROM activity_logs WHERE user_id IN (SELECT id FROM users WHERE username='tst_em'); DELETE FROM faculty_totp WHERE user_id IN (SELECT id FROM users WHERE username='tst_em'); DELETE FROM notifications WHERE user_id IN (SELECT id FROM users WHERE username='tst_em'); DELETE FROM users WHERE username='tst_em'")
passed=sum(1 for r in results if r[1]); print(f"\n{passed} passed, {len(results)-passed} failed")
