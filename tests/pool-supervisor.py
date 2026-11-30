#!/usr/bin/env python3
import json,pathlib,signal,subprocess,sys,tempfile,time
ROOT=pathlib.Path(__file__).resolve().parents[1]
RUNNER=ROOT/'plugin/bin/queue-runner.py'
if not RUNNER.exists():RUNNER=ROOT/'compliance/bin/queue-runner.py'
checks=[]
def check(ok,label):
 if not ok:raise AssertionError(label)
 checks.append(label)
with tempfile.TemporaryDirectory(prefix='jyc-pool-supervisor-') as temp:
 folder=pathlib.Path(temp);settings=folder/'settings.json';events=folder/'events.jsonl';events.write_text('')
 fake=folder/'fake-wp.py';fake.write_text('''import fcntl,json,os,pathlib,sys,time
assert 'compliance' in sys.argv, 'Command namespace mismatch'
root=pathlib.Path(next(a[7:] for a in sys.argv if a.startswith('--path=')))
if 'worker-config' in sys.argv:print((root/'settings.json').read_text())
else:
 slot=int(next(a[7:] for a in sys.argv if a.startswith('--slot=')))
 def record(event):
  with (root/'events.jsonl').open('a') as f:
   fcntl.flock(f,fcntl.LOCK_EX);f.write(json.dumps({'event':event,'slot':slot,'pid':os.getpid(),'time':time.time(),'canonical_url':any(a=='--url=https://fixture.invalid/' for a in sys.argv)})+'\\n');f.flush()
 record('start');time.sleep(.6);record('end')
''')
 cfg={'parallelism':3,'interval':1,'paused':False,'active':True,'ready':100,'site_url':'https://fixture.invalid/'};settings.write_text(json.dumps(cfg))
 runner=subprocess.Popen([sys.executable,str(RUNNER),'--php',sys.executable,'--wp',str(fake),'--path',str(folder)],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
 try:
  time.sleep(3);cfg['parallelism']=1;settings.write_text(json.dumps(cfg));reduced=time.time()
  time.sleep(2);cfg['paused']=True;settings.write_text(json.dumps(cfg));paused=time.time()
  time.sleep(2);runner.send_signal(signal.SIGTERM);out,err=runner.communicate(timeout=5)
 finally:
  if runner.poll() is None:runner.kill();runner.communicate()
 data=[json.loads(line) for line in events.read_text().splitlines()];active=set();maximum=0;last_end={};gaps=[]
 for item in data:
  if item['event']=='start':
   active.add(item['pid']);maximum=max(maximum,len(active))
   if item['slot'] in last_end:gaps.append(item['time']-last_end[item['slot']])
  else:active.discard(item['pid']);last_end[item['slot']]=item['time']
 check(runner.returncode==0 and not err,'supervisor shuts down cleanly without shell execution or orphaned children')
 check(maximum==3,'supervisor starts three independent batch processes concurrently')
 check(gaps and min(gaps)>=.99,'each slot respects its configured interval after a batch finishes')
 check(not any(d['event']=='start' and d['slot']>1 and d['time']>reduced+1.5 for d in data),'supervisor applies a lower process count after refreshing backend settings')
 check(not any(d['event']=='start' and d['time']>paused+1.5 for d in data),'pause stops new dispatch while existing batches finish')
 check(not active,'all worker children finish before supervisor shutdown')
 check(all(d['canonical_url'] for d in data),'every worker boots with the canonical site URL and HTTPS context')
print(json.dumps({'passed':len(checks),'tests':checks},ensure_ascii=False,indent=2))
