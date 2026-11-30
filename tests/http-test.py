#!/usr/bin/env python3
"""Real HTTP checks against the isolated localhost fixture site."""
import concurrent.futures, http.cookiejar, json, re, secrets, time, urllib.request, urllib.error
BASE='http://localhost:18082'
results=[]
def check(ok,label):
    results.append({'test':label,'pass':bool(ok)})
    if not ok: raise AssertionError(label)
def call(path,method='GET',data=None,headers=None):
    request=urllib.request.Request(BASE+path,data=json.dumps(data).encode() if data is not None else None,method=method,headers=headers or {})
    try: response=urllib.request.urlopen(request,timeout=30)
    except urllib.error.HTTPError as error: response=error
    body=response.read().decode()
    try: parsed=json.loads(body)
    except json.JSONDecodeError: parsed=body
    return response.status,parsed,response.headers
def cookie(headers):return '; '.join(x.split(';',1)[0] for x in headers.get_all('Set-Cookie',[]))
try:
    code,session,headers=call('/?rest_route=/compliance/v1/phone/session')
    check(code==200 and session['mock'],'local test fixture explicitly identified')
    check('no-store' in headers.get('Cache-Control',''),'verification session response cannot be cached')
    cookies=cookie(headers)
    phone='199'+str(secrets.randbelow(100000000)).zfill(8)
    hdr={'Cookie':cookies,'Origin':BASE,'Content-Type':'application/json','X-JYC-CSRF':session['csrf']}
    code,send,_=call('/?rest_route=/compliance/v1/phone/send','POST',{'phone':phone,'consent':True},hdr)
    check(code==200,'browser-style HTTP SMS send succeeds')
    def verify(_):return call('/?rest_route=/compliance/v1/phone/verify','POST',{'challenge':send['challenge'],'code':'654321'},hdr)
    with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool: replies=list(pool.map(verify,range(2)))
    check(sum(r[0]==200 for r in replies)==1,'concurrent verification consumes a proof exactly once')
    check(all(r[0] in [200,409] for r in replies),'concurrent loser fails closed instead of creating a duplicate login')
    success=next(r for r in replies if r[0]==200)
    check(success[1]['redirect']==BASE+'/','empty redirect falls back to home page')
    cookies+='; '+cookie(success[2])
    code,bootstrap,session_headers=call('/wp-admin/admin-ajax.php?action=jyc_phone_session',headers={'Cookie':cookies})
    check(code==200 and bootstrap['data']['logged_in'] and bootstrap['data']['verified'],'real WordPress login cookie authorizes the verified account')
    check('no-store' in session_headers.get('Cache-Control',''),'authentication bootstrap is never shared through page caches')
    nonce=bootstrap['data']['nonce']
    check(bool(nonce),'fresh authenticated REST nonce is available without a login Page')
    hdr={'Cookie':cookies,'Origin':BASE,'Content-Type':'application/json','X-WP-Nonce':nonce}
    code,comment,_=call('/?rest_route=/wp/v2/comments','POST',{'post':int(__import__('sys').argv[1]),'content':'HTTP 并发验收 '+secrets.token_hex(4)},hdr)
    if code==400 and comment.get('code')=='comment_flood':
        time.sleep(16)  # Respect core's IP flood protection; never disable it for tests.
        code,comment,_=call('/?rest_route=/wp/v2/comments','POST',{'post':int(__import__('sys').argv[1]),'content':'HTTP 并发验收 '+secrets.token_hex(4)},hdr)
    if code!=201 or comment.get('status')!='hold': print(json.dumps({'comment_status':code,'comment_response':comment},ensure_ascii=False))
    check(code==201 and comment['status']=='hold','authenticated REST comment is held for review')
    flood_code,flood,_=call('/?rest_route=/wp/v2/comments','POST',{'post':int(__import__('sys').argv[1]),'content':'原生防灌水验收 '+secrets.token_hex(4)},hdr)
    check(flood_code==400 and flood.get('code')=='comment_flood','native WordPress comment flood protection remains active')
    code,_,_=call('/?rest_route=/wp/v2/comments/'+str(comment['id']))
    check(code in [401,403,404],'pending comment is not visible through public REST reads')
    code,html,_=call('/wp-admin/admin.php?page=compliance',headers={'Cookie':cookies})
    check(code==403,'subscriber cannot access verification records or moderation reports')
    print(json.dumps({'passed':len(results),'results':results},ensure_ascii=False,indent=2))
except Exception as error:
    print(json.dumps({'error':str(error),'results':results},ensure_ascii=False,indent=2));raise
