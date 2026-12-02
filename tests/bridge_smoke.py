"""Checks a running local bridge configured with BRIDGE_SIMULATE=1."""
import hashlib
import hmac
import json
import os
import secrets
import time
from urllib.error import HTTPError
from urllib.request import Request, urlopen

key = os.environ['BRIDGE_KEY'].encode()
origin = os.environ['BRIDGE_ORIGIN']
nonce = secrets.token_hex(24)
expires = int(time.time()) + 40


def mac(value):
    return hmac.new(key,value.encode(),hashlib.sha256).hexdigest()


def request(method, supplied_origin, status, data=None):
    headers = {'Origin':supplied_origin,'Access-Control-Request-Method':'POST','Content-Type':'application/json'}
    request = Request('http://127.0.0.1:8765/presence',None if data is None else json.dumps(data).encode(),headers,method=method)
    try:
        response = urlopen(request,timeout=5)
    except HTTPError as error:
        response = error
    with response:
        assert response.code == status,(status,response.code)
        expected = origin if supplied_origin == origin else None
        assert response.headers.get('Access-Control-Allow-Origin') == expected
        return response.read()


body = {'nonce':nonce,'expires':expires,'signature':mac(f'challenge|{nonce}|{expires}')}
request('OPTIONS',origin,204)
request('POST','http://different.invalid',403,body)
request('POST',origin,400,dict(body,signature='0'*64))
request('POST',origin,400,dict(body,expires=int(time.time())-1))
result = json.loads(request('POST',origin,200,body))
assert result['proof'] == mac(f'present|{nonce}|{expires}')
print('PASS: loopback bridge simulation, CORS allowlist, bad/expired challenge, valid proof')
