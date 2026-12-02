"""Run only against a new disposable database loaded with schema.sql and demo.sql."""
import argparse
from concurrent.futures import ThreadPoolExecutor
from html import unescape
from http.cookiejar import CookieJar
import json
import re
from threading import Barrier
from urllib.error import HTTPError
from urllib.parse import urlencode
from urllib.request import HTTPCookieProcessor, Request, build_opener, urlopen


class Browser:
    def __init__(self, base):
        self.base = base.rstrip('/') + '/'
        self.client = build_opener(HTTPCookieProcessor(CookieJar()))
        self.csrf = ''

    def request(self, route, data=None, expect=200):
        body = urlencode(data).encode() if data is not None else None
        try:
            result = self.client.open(self.base + route, body, timeout=12)
        except HTTPError as error:
            result = error
        with result:
            text = result.read().decode()
            assert result.code == expect, (route, data and data.get('action'), result.code, expect, text[:140])
            return text

    def page(self, route):
        text = self.request(route)
        found = re.search(r'(?:name="csrf" value|data-csrf)="([a-f0-9]{64})"', text)
        if found:
            self.csrf = found[1]
        return text

    def post(self, route, action, expect=200, **fields):
        return self.request(route, dict(csrf=self.csrf, action=action, **fields), expect)

    def login(self, username, password):
        self.page('?p=staff')
        self.post('?p=staff', 'login', username=username, password=password)
        self.page('?p=staff')

    def issue(self, service, registration='walkin', repeat=False, **fields):
        page = self.page('')
        nonce = re.search('name="request" value="([a-f0-9]+)"', page)[1]
        if registration=='card':
            challenge=unescape(re.search(r'data-challenge="([^"]+)"',page)[1])
            request=Request('http://127.0.0.1:8765/presence',challenge.encode(),
                {'Origin':self.base.rstrip('/'),'Content-Type':'application/json'},method='POST')
            with urlopen(request,timeout=5) as result:
                fields['proof']=json.load(result)['proof']
        data = dict(request=nonce, service=service, registration=registration, **fields)
        receipt = self.post('', 'issue', **data)
        assert 'data:image/svg+xml;base64,' in receipt
        label = re.search('<p class="number">([A-Z][0-9]+)</p>', receipt)[1]
        token = re.search(r'\?p=status#([a-f0-9]{64})', receipt)[1]
        if repeat:
            assert token in self.post('', 'issue', **data)
        return label, token

    def status(self, token):
        return json.loads(self.post('?p=status', 'status', token=token))


def ticket_id(page, label):
    match = re.search(fr'<article><h3>{label}.*?</article>', page, re.S)
    assert match, label
    return int(re.search(r'name="id" value="(\d+)"', match[0])[1])


def run(args):
    kiosk, phone, other_phone = (Browser(args.base) for _ in range(3))
    staff1, staff2 = Browser(args.base), Browser(args.second or args.base)
    triage, admin = Browser(args.base), Browser(args.base)
    assert json.loads(kiosk.request('?p=health')) == {'ok': True}
    kiosk.page('')
    kiosk.post('?p=staff','call',403,counter=4)
    staff1.login('staff1',args.password)
    staff2.login('staff2',args.password)
    triage.login('triage1',args.password)
    admin.login('admin1',args.password)
    for staff, counter in [('staff1',4),('staff1',5),('staff2',4),('staff2',5),('staff2',7)]:
        html = admin.page('?p=staff')
        user = re.search(rf'<option value="(\d+)">{staff}</option>',html)[1]
        admin.post('?p=staff','catalog',kind='assignment',counter=counter,target=user,enabled=1)
    staff1.post('?p=staff','call',403,counter=7,service=5)
    first, token1 = kiosk.issue(3, repeat=True)
    second, token2 = kiosk.issue(3,'existing',reference='DEMO002')
    third, token3 = kiosk.issue(3,'new')
    assert [first,second,third] == ['C001','C002','C003']
    if args.bridge:
        assert kiosk.issue(8,'card')[0]=='H001'
    phone.page('?p=status')
    other_phone.page('?p=status')
    assert phone.status(token2)['ahead'] == 1
    other_phone.post('?p=status','status',404,token='0'*64)
    other_phone.post('?p=status','rate',400,token=token2,score=5)
    page = triage.page('?p=staff')
    id2,id3 = ticket_id(page,second),ticket_id(page,third)
    staff1.post('?p=staff','priority',403,id=id2,value=2)
    triage.post('?p=staff','priority',id=id2,value=2)
    triage.post('?p=staff','emergency',400,id=id3)
    triage.post('?p=staff','emergency',id=id3,value=1)
    assert phone.status(token2)['ahead']==0 and phone.status(token1)['ahead']==1
    assert phone.status(token3)['eta'] is None
    initial=json.loads(phone.request('?p=events'))['cursor']
    staff1.post('?p=staff','call',counter=4,service=3)
    staff2.post('?p=staff','call',409,counter=4,service=3)
    staff1.post('?p=staff','recall',id=id2)
    events=json.loads(phone.request(f'?p=events&after={initial}'))
    assert [event['number'] for event in events['events']] == [2,2]
    assert 'demo_ref' not in json.dumps(events)
    staff1.post('?p=staff','start',id=id2)
    staff1.post('?p=staff','hold',id=id2)
    assert phone.status(token2)['state'] != phone.status(token1)['state']
    staff1.post('?p=staff','return',id=id2)

    barrier = Barrier(2)
    def call(browser,counter):
        barrier.wait()
        browser.post('?p=staff','call',counter=counter,service=3)
    with ThreadPoolExecutor(max_workers=2) as pool:
        futures = [pool.submit(call,staff1,4),pool.submit(call,staff2,5)]
        for future in futures:
            future.result()
    first_status, second_status = phone.status(token1), phone.status(token2)
    assert first_status['counter'] and second_status['counter'] and first_status['counter'] != second_status['counter']
    assert len(json.loads(phone.request('?p=events'))['active'])==2
    staff1.post('?p=staff','transfer',id=id2,value=5)
    staff1.post('?p=staff','transfer',409,id=id2,value=5)
    assert phone.status(token2)['label']=='E001'
    staff2.post('?p=staff','call',counter=7,service=5)
    dest=ticket_id(staff2.page('?p=staff'),'E001')
    staff2.post('?p=staff','start',id=dest)
    staff2.post('?p=staff','done',id=dest)
    assert phone.status(token2)['canRate']
    phone.post('?p=status','rate',token=token2,score=5)
    other_phone.post('?p=status','rate',token=token2,score=1)
    assert not phone.status(token2)['canRate']
    report=admin.page('?p=staff')
    assert '5.00' in report and 'emergency' in report and 'transfer' in report
    assert 'DEMO002' not in report
    # V1.1: ตู้แสดงจำนวนคิวรอ, จอแสดงประวัติเรียก, หน้าช่องมีสัญญาณอัปเดต, รายงาน CSV
    assert 'รออยู่' in kiosk.page('') or 'ไม่มีคิวรอ' in kiosk.page('')
    recent=json.loads(phone.request('?p=events'))['recent']
    assert any(row['code']=='C' and row['number']==2 for row in recent) and 'demo_ref' not in json.dumps(recent)
    staff_page=staff1.page('?p=staff')
    sig=int(re.search(r'id="pulse" data-sig="(\d+)"',staff_page)[1])
    assert json.loads(staff1.request('?p=pulse'))['sig']==sig
    kiosk.issue(3)
    assert json.loads(staff1.request('?p=pulse'))['sig']>sig
    phone.request('?p=pulse',expect=403)
    staff1.request('?p=report',expect=403)
    csv_text=admin.request('?p=report')
    assert csv_text.startswith('\ufeff') and 'รวมทุกบริการ' in csv_text and 'คะแนนเฉลี่ย' in csv_text
    assert 'รวมทุกบริการ' in report and 'จำนวนผู้รับบัตรคิวรายชั่วโมง' in report
    print('PASS: health, signup modes, duplicate submit, QR markup, ETA, RBAC, triage, emergency, recall, hold, return, concurrent calls, transfer, rating, report and audit, V1.1 pulse/recent/CSV/kiosk counts')


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--base',default='http://localhost:8080')
    parser.add_argument('--second',help='Optional second PHP worker pointed at the same disposable DB')
    parser.add_argument('--bridge',action='store_true',help='Check issue flow with a running simulated local bridge')
    parser.add_argument('--password',required=True,help='Disposable test password only')
    run(parser.parse_args())
