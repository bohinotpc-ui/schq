'use strict';
const byId = id => document.getElementById(id);
const print = byId('print');
if (print) print.addEventListener('click', () => window.print());

const receipt = document.querySelector('.receipt[data-return]');
if (receipt) {
    // ไม่ให้ QR ของผู้รับบริการคนก่อนค้างบนตู้: กลับหน้ารับคิวอัตโนมัติ
    let left = Number(receipt.dataset.return) || 30;
    const note = byId('return-note');
    const tick = () => {
        if (note) note.textContent = 'กลับหน้ารับคิวใน ' + left + ' วินาที';
        if (left-- <= 0) location.replace('./');
    };
    tick();
    setInterval(tick, 1000);
    if (receipt.dataset.autoprint === '1') {
        window.addEventListener('afterprint', () => { left = Math.min(left, 5); });
        setTimeout(() => window.print(), 400);
    }
}

const pulse = byId('pulse');
if (pulse) {
    // หน้าช่องบริการ/คัดกรอง: โหลดใหม่เองเมื่อคิวเปลี่ยน ยกเว้นกำลังกรอกฟอร์มอยู่
    let dirty = false;
    const notice = byId('pulse-notice');
    const touched = () => { dirty = true; };
    document.addEventListener('input', touched);
    document.addEventListener('change', touched);
    async function check() {
        if (document.hidden) return;
        try {
            const response = await fetch('?p=pulse', {cache: 'no-store'});
            if (response.status === 403) { location.replace('?p=staff'); return; }
            if (!response.ok) return;
            const value = await response.json();
            if (String(value.sig) === pulse.dataset.sig) return;
            if (dirty || document.querySelector('form :focus')) notice.hidden = false;
            else location.replace('?p=staff&auto=1');
        } catch { /* เครือข่ายขาดชั่วคราว ลองรอบถัดไป */ }
    }
    setInterval(check, 5000);
}

const mode = byId('mode');
if (mode) {
    const bridge = byId('bridge');
    const proof = mode.form.elements.proof;
    function selectMode() {
        byId('demo-ref').hidden = mode.value !== 'existing';
        if (bridge) bridge.hidden = mode.value !== 'card';
    }
    mode.addEventListener('change', selectMode);
    selectMode();
    if (bridge) byId('read-card').addEventListener('click', async () => {
        const button = byId('read-card');
        const result = byId('card-result');
        button.disabled = true;
        proof.value = '';
        result.textContent = 'กำลังตรวจเครื่องอ่าน';
        try {
            const response = await fetch('http://127.0.0.1:8765/presence', {
                method: 'POST', headers: {'Content-Type':'application/json'},
                body: bridge.dataset.challenge, signal: AbortSignal.timeout(4500)
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            proof.value = data.proof;
            result.textContent = 'พบบัตรแล้ว เลือกประเภทบริการได้';
        } catch {
            result.textContent = 'ตรวจบัตรไม่ได้ โหลดหน้าใหม่เพื่อลองอีกครั้ง หรือเลือกรับคิวทั่วไป';
        } finally {
            button.disabled = false;
        }
    });
}

const statusPane = byId('status');
if (statusPane) {
    const token = location.hash.slice(1);
    if (token) history.replaceState(null, '', location.pathname + location.search);
    const rating = byId('rating');
    const state = byId('queue-state');
    let inFlight = false;
    async function refresh(action, score) {
        if (inFlight) return;
        inFlight = true;
        try {
            const body = new URLSearchParams({action, token, csrf:statusPane.dataset.csrf, score});
            const response = await fetch('?p=status',{method:'POST',body});
            const value = await response.json();
            if (!response.ok) {
                state.textContent = value.error;
                rating.hidden = true;
                return;
            }
            const parts = [value.label, value.state, value.counter];
            if (value.ahead !== null) parts.push('คิวก่อนหน้า '+value.ahead);
            if (value.eta !== null) parts.push('รอประมาณ '+(value.eta === 0 ? 'ไม่ถึง 1' : value.eta)+' นาที');
            if (action === 'rate') byId('rating').insertAdjacentText('afterend','ได้รับคะแนนแล้ว');
            state.textContent = parts.filter(Boolean).join(' · ');
            rating.hidden = !value.canRate;
        } catch {
            state.textContent = 'เชื่อมต่อไม่ได้ กำลังลองใหม่';
        } finally { inFlight = false; }
    }
    rating.addEventListener('submit', event => {
        event.preventDefault();
        refresh('rate',rating.elements.score.value);
    });
    if (token) {
        refresh('status','');
        setInterval(() => refresh('status',''), 8000);
    } else state.textContent = 'กรุณาสแกน QR จากบัตรคิวอีกครั้ง';
}

const display = byId('display');
if (display) {
    const speech = window.speechSynthesis;
    const voiceButton = byId('voice');
    let thaiVoice = null;
    let audio = null;
    let enabled = false;
    let cursor = null;
    let speaking = Promise.resolve();
    const fresh = new Map();
    const label = row => row.code + String(row.number).padStart(3,'0');
    const letters = ['เอ','บี','ซี','ดี','อี','เอฟ','จี','เอช','ไอ','เจ','เค','แอล','เอ็ม','เอ็น','โอ','พี','คิว','อาร์','เอส','ที','ยู','วี','ดับเบิลยู','เอ็กซ์','วาย','แซด'];
    const digits = ['ศูนย์','หนึ่ง','สอง','สาม','สี่','ห้า','หก','เจ็ด','แปด','เก้า'];
    const isThai = voice => /^th([-_]|$)/i.test(voice.lang);
    function pickVoice() {
        const voices = speech ? speech.getVoices() : [];
        return voices.find(v => isThai(v) && v.localService) || voices.find(isThai) || null;
    }
    function showVoiceState() {
        if (!enabled) return;
        voiceButton.textContent = thaiVoice ? 'เปิดเสียงประกาศแล้ว' : 'เปิดเสียงเตือนแล้ว (ไม่พบเสียงพูดภาษาไทย)';
    }
    if (speech) speech.addEventListener('voiceschanged', () => {
        if (enabled && !thaiVoice) { thaiVoice = pickVoice(); showVoiceState(); }
    });
    function chime() {
        if (!audio) return Promise.resolve();
        const start = audio.currentTime + 0.05;
        [[988, 0], [784, 0.38]].forEach(([frequency, delay]) => {
            const tone = audio.createOscillator();
            const gain = audio.createGain();
            tone.type = 'sine';
            tone.frequency.value = frequency;
            gain.gain.setValueAtTime(0.0001, start + delay);
            gain.gain.exponentialRampToValueAtTime(0.35, start + delay + 0.03);
            gain.gain.exponentialRampToValueAtTime(0.0001, start + delay + 0.7);
            tone.connect(gain).connect(audio.destination);
            tone.start(start + delay);
            tone.stop(start + delay + 0.75);
        });
        return new Promise(resolve => setTimeout(resolve, 1200));
    }
    function say(text) {
        if (!thaiVoice) return Promise.resolve();
        return new Promise(resolve => {
            const sound = new SpeechSynthesisUtterance(text);
            sound.voice = thaiVoice;
            sound.lang = thaiVoice.lang;
            sound.rate = 0.9;
            const timer = setTimeout(resolve, 12000);
            sound.onend = sound.onerror = () => { clearTimeout(timer); resolve(); };
            speech.speak(sound);
        });
    }
    function announce(row) {
        const spoken = String(row.number).padStart(3,'0').split('').map(d => digits[Number(d)]).join(' ');
        const text = 'ขอเชิญหมายเลข ' + letters[row.code.charCodeAt(0)-65] + ' ' + spoken + ' ที่ ' + row.name;
        speaking = speaking.then(chime).then(() => say(text)).catch(() => {});
    }
    voiceButton.addEventListener('click', () => {
        enabled = true;
        const Context = window.AudioContext || window.webkitAudioContext;
        if (Context && !audio) audio = new Context();
        if (audio) audio.resume();
        thaiVoice = pickVoice();
        showVoiceState();
        speaking = speaking.then(chime).then(() => say('เปิดเสียงประกาศแล้ว'));
    });
    const full = byId('fullscreen');
    if (!document.documentElement.requestFullscreen) full.hidden = true;
    full.addEventListener('click', () => {
        if (document.fullscreenElement) document.exitFullscreen();
        else document.documentElement.requestFullscreen().catch(() => {});
    });
    const clock = byId('clock');
    const showTime = () => { clock.textContent = new Date().toLocaleTimeString('th-TH', {hour:'2-digit', minute:'2-digit'}) + ' น.'; };
    showTime();
    setInterval(showTime, 10000);

    function render(data) {
        const now = Date.now();
        for (const [key, until] of fresh) if (until < now) fresh.delete(key);
        const cards = data.active.map(row => {
            const card = document.createElement('article');
            if (fresh.has(label(row) + '|' + row.name)) card.className = 'fresh';
            const number = document.createElement('p');
            number.className = 'number';
            number.textContent = label(row);
            const counter = document.createElement('strong');
            counter.textContent = row.name;
            card.append(number, counter);
            return card;
        });
        byId('boards').replaceChildren(...cards);
        byId('connection').textContent = cards.length ? '' : 'ยังไม่มีคิวที่กำลังเรียกหรือให้บริการ';
        byId('recent').replaceChildren(...(data.recent || []).map(row => {
            const item = document.createElement('li');
            const number = document.createElement('strong');
            number.textContent = label(row);
            item.append(number, ' ' + row.name + ' · ' + row.time + ' น.');
            return item;
        }));
    }
    async function poll() {
        try {
            const response = await fetch('?p=events'+(cursor === null ? '' : '&after='+cursor), {cache:'no-store'});
            if (!response.ok) throw new Error();
            const data = await response.json();
            for (const row of data.events) fresh.set(label(row) + '|' + row.name, Date.now() + 10000);
            render(data);
            cursor = data.cursor;
            if (enabled) for (const row of data.events) announce(row);
        } catch {
            byId('connection').textContent = 'ขาดการเชื่อมต่อชั่วคราว ข้อมูลบนจออาจล้าสมัย';
        } finally { setTimeout(poll, 1500); }
    }
    poll();
}
