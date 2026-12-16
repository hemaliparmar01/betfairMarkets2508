"""Passive Telegram input only; all validation and delivery remain in Laravel."""
import asyncio
import fcntl
import json
import logging
import os
import re
import shutil
import sys
import urllib.error
import urllib.request
from pathlib import Path

try:
    from telethon import TelegramClient, events
except ImportError:
    raise SystemExit('Install Telethon 1.45 in the TELEGRAM_PYTHON environment first.')

os.umask(0o077)
logging.basicConfig(level=logging.CRITICAL)
session = Path(os.environ['TELEGRAM_SESSION_FILE']).expanduser()
session.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
session.parent.chmod(0o700)
session_lock = Path(str(session) + '.listener.lock').open('a')
try:
    fcntl.flock(session_lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
except BlockingIOError:
    session_lock.close()
    raise SystemExit('Another source process is using this session. Stop it before starting a new listener.')
client = TelegramClient(str(session), int(os.environ['TELEGRAM_API_ID']),
                        os.environ['TELEGRAM_API_HASH'], sequential_updates=True,
                        auto_reconnect=True)


def tsv_team_header(payload):
    """Recover name columns around VS or a live score, including wrapped and numbered names."""
    import csv
    import io
    words = []
    for row in csv.DictReader(io.StringIO(payload), delimiter='\t'):
        try:
            if row.get('level') != '5' or float(row['conf']) < 45:
                continue
            text = row['text'].strip()
            words.append({'text': text, 'x': int(row['left']), 'y': int(row['top']),
                          'w': int(row['width']), 'h': int(row['height'])})
        except (KeyError, ValueError, TypeError):
            continue
        if len(words) >= 4096:
            break
    anchors = [word for word in words
               if re.fullmatch(r'(?:vs\.?|[0-9]{1,2}[:–-][0-9]{1,2})', word['text'], re.I)]
    for separator in words:
        if separator['text'] not in {':', '-', '–'}:
            continue
        same_line = [word for word in words
                     if abs(word['y'] + word['h'] / 2 - separator['y'] - separator['h'] / 2) <= max(5, separator['h'])]
        left = max((word for word in same_line if word['x'] + word['w'] <= separator['x']),
                   key=lambda word: word['x'] + word['w'], default=None)
        right = min((word for word in same_line if word['x'] >= separator['x'] + separator['w']),
                    key=lambda word: word['x'], default=None)
        if left is None or right is None or not all(re.fullmatch(r'[0-9]{1,2}', word['text']) for word in (left, right)):
            continue
        if separator['x'] - left['x'] - left['w'] > max(12, left['h']) or right['x'] - separator['x'] - separator['w'] > max(12, right['h']):
            continue
        anchors.append({'text': left['text'] + ':' + right['text'], 'x': left['x'],
                        'y': min(left['y'], right['y']), 'w': right['x'] + right['w'] - left['x'],
                        'h': max(left['h'], right['h'])})
    market_top = min((word['y'] for word in words
                      if re.match(r'^(Total|Registration|Download)\b', word['text'], re.I)), default=float('inf'))
    pairs = []
    for vs in anchors:
        if vs['y'] >= market_top:
            continue
        center = vs['y'] + vs['h'] / 2
        height = max(vs['h'], 8)
        bottom = min([word['y'] for word in words if word['y'] > center
                      and re.match(r'^(Total|Status|Over|Under|Registration|Download)\b', word['text'], re.I)]
                     + [center + height * 2.5])
        names = []
        for side in ('home', 'away'):
            candidates = []
            for word in words:
                middle = word['y'] + word['h'] / 2
                if middle < center - height * 1.4 or word['y'] >= bottom:
                    continue
                if side == 'home' and word['x'] + word['w'] >= vs['x']:
                    continue
                if side == 'away' and word['x'] <= vs['x'] + vs['w']:
                    continue
                text = word['text'].strip(',|()[]{}')
                if not re.fullmatch(r"(?:[^\W\d_][\w.'’/-]*|[0-9]{1,4}\.?)", text, re.UNICODE):
                    continue
                if len(text) <= 2 and not re.fullmatch(r'[0-9]{1,2}\.?', text) and text.upper() not in {'CS', 'FC', 'AC', 'AS', 'SC', 'CF', 'US', 'IF'}:
                    continue
                candidates.append({**word, 'text': text})
            lines = []
            for word in sorted(candidates, key=lambda item: (item['y'] + item['h'] / 2, item['x'])):
                middle = word['y'] + word['h'] / 2
                line = next((line for line in lines if abs(line['center'] - middle) <= max(5, word['h'] * .7)), None)
                if line is None:
                    line = {'center': middle, 'words': []}
                    lines.append(line)
                line['words'].append(word)
            selected_words = []
            for line in lines:
                clusters = []
                for word in sorted(line['words'], key=lambda item: item['x']):
                    previous = clusters[-1][-1] if clusters else None
                    gap = word['x'] - previous['x'] - previous['w'] if previous else 0
                    if previous is None or gap > max(12, min(previous['h'], word['h']) * 1.2):
                        clusters.append([])
                    clusters[-1].append(word)
                # Shirt/crest text sits between the outer team name and the central score/VS.
                # Keep the outer text cluster on each line, preserving wrapped club names.
                if clusters:
                    selected_words.extend(clusters[0] if side == 'home' else clusters[-1])
            name = ' '.join(word['text'] for word in selected_words)
            if len(name) < 3 or len(name) > 120 or not any(character.isalpha() for character in name) or re.search(r'\b(Football|League|Accepted|Leave|Reply|Registration|Download)\b', name, re.I):
                break
            names.append(name)
        if len(names) == 2:
            pairs.append(tuple(names))
    unique = list(dict.fromkeys(pairs))
    return f'Match: {unique[0][0]} VS {unique[0][1]}' if len(unique) == 1 else ''


def hocr_team_header(payload):
    """Tesseract 3 supplies word positions as hOCR rather than TSV."""
    from html.parser import HTMLParser

    class Words(HTMLParser):
        def __init__(self):
            super().__init__()
            self.word = None
            self.depth = 0
            self.rows = []

        def handle_starttag(self, tag, attributes):
            attributes = dict(attributes)
            if self.word is not None:
                self.depth += 1
            elif 'ocrx_word' in attributes.get('class', '').split():
                bbox = re.search(r'\bbbox (\d+) (\d+) (\d+) (\d+)', attributes.get('title', ''))
                confidence = re.search(r'\bx_wconf (\d+)', attributes.get('title', ''))
                if bbox and confidence:
                    self.word = [*map(int, bbox.groups()), int(confidence.group(1)), '']
                    self.depth = 1

        def handle_data(self, data):
            if self.word is not None:
                self.word[-1] += data

        def handle_endtag(self, tag):
            if self.word is not None:
                self.depth -= 1
                if self.depth == 0:
                    x, y, right, bottom, confidence, text = self.word
                    self.rows.append(f'5\t1\t1\t1\t1\t1\t{x}\t{y}\t{right-x}\t{bottom-y}\t{confidence}\t{text.strip()}')
                    self.word = None

    parser = Words()
    parser.feed(payload[:300000])
    header = 'level\tpage_num\tblock_num\tpar_num\tline_num\tword_num\tleft\ttop\twidth\theight\tconf\ttext\n'
    return tsv_team_header(header + '\n'.join(parser.rows))


async def main():
    if '--check' in sys.argv:
        print('Checking source connection...', flush=True)
    await asyncio.wait_for(client.connect(), timeout=20)
    if not await asyncio.wait_for(client.is_user_authorized(), timeout=15):
        if '--login' not in sys.argv:
            raise SystemExit('Owner login required: php artisan telegram:listen --source --login')
        phone = os.environ.get('TELEGRAM_PHONE', '').strip()
        if phone:
            await client.start(phone=phone)
        else:
            await client.start()
    if session.exists():
        session.chmod(0o600)
    if '--login' in sys.argv:
        print('Source session authorized. Start telegram:listen --source without --login.')
        await client.disconnect()
        return
    source = os.environ.get('TELEGRAM_SOURCE_CHANNEL', 'wageroddss')
    if '--check' in sys.argv:
        print('Source session authorized. Checking channel access...', flush=True)
    entity = await asyncio.wait_for(client.get_entity(source), timeout=15)
    if '--check' in sys.argv:
        print('Source session authorized and channel accessible. No alerts were delivered.', flush=True)
        await client.disconnect()
        return
    print(f'Source channel resolved: {getattr(entity, "title", source)} (id={getattr(entity, "id", "unknown")}).', flush=True)
    ocr = shutil.which('tesseract')
    psm_option = '--psm'
    modern_ocr = False
    if not ocr:
        print('Tesseract is unavailable. Telegram image alerts require it.', file=sys.stderr)
    else:
        probe = await asyncio.create_subprocess_exec(
            ocr, '--version', stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.STDOUT,
        )
        try:
            version_text, _ = await asyncio.wait_for(probe.communicate(), timeout=5)
        except asyncio.TimeoutError:
            if probe.returncode is None:
                probe.kill()
            await probe.wait()
            raise SystemExit('Tesseract compatibility check timed out.')
        version = re.search(rb'\btesseract\s+(\d+)\.', version_text.lower())
        if version is None:
            raise SystemExit(f'Tesseract version could not be identified (exit {probe.returncode}).')
        modern_ocr = int(version.group(1)) >= 4
        if int(version.group(1)) < 4:
            psm_option = '-psm'
        print(f'Telegram image OCR ready ({psm_option}).', flush=True)

    image_text_cache = {}

    @client.on(events.NewMessage(chats=entity, incoming=True))
    @client.on(events.MessageEdited(chats=entity, incoming=True))
    async def receive(event):
        print(f'Source post {event.id} received (photo={bool(event.photo)}).', flush=True)
        for attempt in range(3):
            try:
                await forward(event)
                return
            except Exception as error:
                print(f'Source post {event.id} processing failed ({type(error).__name__}, attempt {attempt + 1}/3).', file=sys.stderr, flush=True)
                if attempt < 2:
                    await asyncio.sleep(2)

    async def forward(event):
        reply = await asyncio.wait_for(event.get_reply_message(), timeout=15) if event.is_reply else None
        text = event.raw_text or ''
        if ocr and event.photo:
            try:
                photo_id = getattr(event.photo, 'id', None)
                extracted_text = image_text_cache.get(photo_id) if photo_id is not None else None
                if extracted_text is None:
                    photo = await asyncio.wait_for(event.download_media(file=bytes), timeout=10)
                    fragments = []
                    if photo:
                        for mode in ('11', '6', '3'):
                            process = await asyncio.create_subprocess_exec(
                                ocr, 'stdin', 'stdout', psm_option, mode, *(['tsv' if modern_ocr else 'hocr'] if mode == '11' else []),
                                stdin=asyncio.subprocess.PIPE, stdout=asyncio.subprocess.PIPE,
                                stderr=asyncio.subprocess.DEVNULL, env={**os.environ, 'OMP_THREAD_LIMIT': '1'},
                            )
                            try:
                                extracted, _ = await asyncio.wait_for(process.communicate(photo), timeout=10)
                            except asyncio.TimeoutError:
                                if process.returncode is None:
                                    process.kill()
                                await process.wait()
                                continue
                            if process.returncode == 0:
                                fragment = extracted.decode('utf-8', errors='replace').strip()
                                fragment = (tsv_team_header(fragment) if modern_ocr else hocr_team_header(fragment)) if mode == '11' else fragment[:3000]
                                if fragment and fragment not in fragments:
                                    fragments.append(fragment)
                            else:
                                print(f'Source post {event.id} image OCR failed (mode {mode}, exit {process.returncode}).', file=sys.stderr)
                    extracted_text = '\n'.join(fragments)
                    if extracted_text and photo_id is not None:
                        if len(image_text_cache) >= 64:
                            image_text_cache.pop(next(iter(image_text_cache)))
                        image_text_cache[photo_id] = extracted_text
                if extracted_text:
                    text = extracted_text + '\n' + text
                    print(f'Source post {event.id} image OCR completed ({len(extracted_text.encode())} bytes, layout-aware plus compatible text modes).', flush=True)
            except (OSError, asyncio.TimeoutError):
                print('Could not read Telegram alert image.', file=sys.stderr)
        if not text.strip():
            print(f'Source post {event.id} skipped: no readable text.', flush=True)
            return
        payload = json.dumps({'source': source, 'message_id': event.id,
                              'sent_at': int((event.edit_date or event.date).timestamp()),
                              'text': text[:8192],
                              'reply_message_id': getattr(reply, 'id', None) if reply else None,
                              'reply_text': (reply.raw_text or '')[:8192] if reply else None}).encode()

        def submit():
            request = urllib.request.Request(os.environ['BF_SOURCE_URL'], data=payload,
                        headers={'Content-Type': 'application/json', 'Accept': 'application/json',
                                 'User-Agent': 'BFMarketsTelegramSource/1.0',
                                 'X-BF-Source-Secret': os.environ['TELEGRAM_SOURCE_SECRET']})
            with urllib.request.urlopen(request, timeout=15) as response:
                return response.status

        while client.is_connected():
            try:
                if await asyncio.to_thread(submit) == 202:
                    print(f'Source post {event.id} acknowledged by Laravel.', flush=True)
                    return
            except urllib.error.HTTPError as error:
                if error.code in (400, 401, 403, 404, 422):
                    print(f'Source post {event.id} rejected by Laravel (HTTP {error.code}).', file=sys.stderr)
                    return
                print(f'Source post {event.id} submission retry (HTTP {error.code}).', file=sys.stderr, flush=True)
            except (OSError, TimeoutError) as error:
                print(f'Source post {event.id} submission retry ({type(error).__name__}).', file=sys.stderr, flush=True)
            await asyncio.sleep(5)

    await client.catch_up()
    print('Passive source listener connected. No messages, reactions or forwards are sent.', flush=True)
    await client.run_until_disconnected()


try:
    asyncio.run(main())
except (KeyboardInterrupt, SystemExit):
    raise
except Exception as error:
    raise SystemExit(f'Source connection failed ({type(error).__name__}). Verify network access, credentials, session and source membership.')
finally:
    session_lock.close()
