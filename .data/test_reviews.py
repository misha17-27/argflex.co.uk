"""Reviews: only a customer's emailed link opens the form.

    python .data/test_reviews.py        (local only: it rewrites data/reviews.php)

The owner closed the open form on 04.12.2026 (see inc/reviews.php). What this
holds:

  * the product page has no form, and /review-send refuses a post without a
    link that checks out — whatever else it carries;
  * a shipped order is emailed once, N days after Shipped, and an order
    imported from the old shop never is;
  * the link opens a form for THAT order and THAT product only: one changed
    character, another product or another order, and there is no form;
  * a review through the link is stored pending, verified, with the order's
    own address, and the same link cannot be used twice;
  * a cancelled order's link opens nothing;
  * once approved, the rating reaches the structured data.

The links are asked of the code that writes the email (.data/review_link.php),
because the suite cannot read the mail. Everything else is asked of the server.
"""
import re, os, json, subprocess, sys, datetime, urllib.request, urllib.parse, urllib.error, http.cookiejar

BASE = 'http://localhost:8124'
ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))
PHP  = os.environ.get('ARGFLEX_PHP', os.path.join('D:', os.sep, 'argflex', 'php', 'php.exe'))
ORD  = os.path.join(ROOT, 'storage/orders')
op   = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from formtoken import Tokens
from orderstore import park
TOK = Tokens(op, BASE)

for stale in ('rate-limits.json', 'review-sweep.txt'):
    try:
        os.remove(os.path.join(ROOT, 'storage', stale))
    except OSError:
        pass

SLUG  = 'submersible-fuel-hose-sae-j30-r10'
OTHER = 'acetylene-hose'
OTHER_OPT = '8mm|1m'          # it is sold in options; an order names one


def get(url):
    try:
        with op.open(BASE + url, timeout=60) as r:
            return r.status, r.read().decode('utf-8', 'replace'), r.geturl()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace'), ''


def post(url, fields):
    if '_form' not in fields and not url.startswith('/admin'):
        fields = {**fields, '_form': TOK.sign(url, fields)}
    data = urllib.parse.urlencode(fields, doseq=True, encoding='utf-8').encode()
    try:
        with op.open(urllib.request.Request(BASE + url, data=data, method='POST'), timeout=60) as r:
            return r.status, r.read().decode('utf-8', 'replace'), r.geturl()
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace'), ''


def token(html):
    m = re.search(r'name="_token" value="([^"]+)"', html)
    return m.group(1) if m else ''


def reviews_src():
    return open(os.path.join(ROOT, 'data/reviews.php'), encoding='utf-8').read()


def settings(days=7, **flags):
    """Save the Products tab with the review flags we want."""
    _, html, _ = get('/admin/settings/products')
    fields = {'_token': token(html), 'default_sort': 'default', 'shop_notice': '',
              'enable_wishlist': 'on', 'enable_compare': 'on', 'low_stock_qty': '2',
              'stock_display': 'low', 'weight_unit': 'kg', 'dimension_unit': 'cm',
              'review_request_days': str(days)}
    for k, v in flags.items():
        if v: fields[k] = 'on'
    post('/admin/settings/products', fields)


def link(ref, slug):
    out = subprocess.run([PHP, os.path.join('.data', 'review_link.php'), ref, slug], cwd=ROOT,
                         capture_output=True, text=True, encoding='utf-8')
    return out.stdout.strip().replace('https://argflex.co.uk', '').replace('http://localhost:8124', '')


def parts(url):
    q = urllib.parse.parse_qs(urllib.parse.urlsplit(url).query)
    return {k: q[k][0] for k in ('o', 'p', 't')}


def place(items, name='Sam Doyle', email='sam@example.com'):
    clear_counters()
    body = post('/checkout/', {'cart': json.dumps([{"slug": s, "option": o, "qty": 1} for s, o in items]),
                               'name': name, 'company': '', 'email': email,
                               'phone': '07000 000111', 'address': '1 Test Road', 'city': 'London',
                               'postcode': 'E18 1AN', 'country': 'GB', 'notes': '',
                               'payment': 'proforma', 'website': ''})[1]
    m = re.search(r'([0-9]{6}-[0-9A-F]{6})', body)
    return m.group(1) if m else ''


def clear_counters():
    try:
        os.remove(os.path.join(ROOT, 'storage', 'rate-limits.json'))
    except OSError:
        pass


def set_status(ref, status):
    _, html, _ = get('/admin/orders/' + ref)
    post('/admin/orders/' + ref, {'_token': token(html), 'status': status, 'note': ''})


def order(ref):
    return json.load(open(os.path.join(ORD, ref + '.json'), encoding='utf-8'))


def backdate_shipped(ref, days):
    o = order(ref)
    at = (datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(days=days)).isoformat(timespec='seconds')
    for ev in o['events']:
        if ev['what'] == 'Status changed' and ev['detail'].endswith('Shipped'):
            ev['at'] = at
    json.dump(o, open(os.path.join(ORD, ref + '.json'), 'w', encoding='utf-8'), indent=2, ensure_ascii=False)


def sweep():
    try:
        os.remove(os.path.join(ROOT, 'storage', 'review-sweep.txt'))
    except OSError:
        pass
    get('/admin/')          # the dashboard runs it after the page


def asked(ref):
    rq = order(ref).get('review_request') or {}
    return bool(rq.get('sent_at') or rq.get('tries'))


FAILS = []
def check(label, ok, extra=''):
    if not ok: FAILS.append(label)
    print(f'  {label:58} {"OK" if ok else "FAILED"}{("  " + extra) if extra else ""}')


SETTINGS = os.path.join(ROOT, 'storage', 'settings.php')
REVIEWS  = os.path.join(ROOT, 'data', 'reviews.php')
KEPT = open(SETTINGS, 'rb').read() if os.path.exists(SETTINGS) else None
KEPT_REVIEWS = open(REVIEWS, 'rb').read()
made = []


def tidy():
    """Put this copy back byte for byte. Registered at exit as well, so a run
    that dies half way cannot leave a test review or test settings behind."""
    for r in made:
        try:
            os.remove(os.path.join(ORD, r + '.json'))
        except OSError:
            pass
    open(REVIEWS, 'wb').write(KEPT_REVIEWS)
    if KEPT is not None:
        open(SETTINGS, 'wb').write(KEPT)
    elif os.path.exists(SETTINGS):
        os.remove(SETTINGS)
    try:
        os.remove(os.path.join(ROOT, 'storage', 'review-sweep.txt'))
    except OSError:
        pass


import atexit
atexit.register(tidy)

_, html, _ = get('/admin/login')
post('/admin/login', {'_token': token(html), 'email': 'admin@argflex.co.uk', 'password': 'Str0ngPass!2026'})
open(os.path.join(ROOT, 'data/reviews.php'), 'w', encoding='utf-8').write(
    "<?php\nif (!defined('ROOT_DIR')) { http_response_code(404); exit; }\n\nreturn [];\n")
park(ORD)

print('SWITCHED OFF')
settings()
_, page, _ = get('/product/' + SLUG + '/')
check('no reviews tab', 'data-tab="reviews"' not in page)
check('no rating in the structured data', '"aggregateRating"' not in page)

print('\nSWITCHED ON: NO OPEN FORM')
settings(enable_reviews=True, review_approval=True)
_, page, _ = get('/product/' + SLUG + '/')
check('the tab appears', 'data-tab="reviews"' in page)
check('there is no form on the product page', 'action="/review-send"' not in page and 'name="rating"' not in page)
check('it says how reviews are written', 'only by customers who ordered' in page)
_, _, url = post('/review-send', {'_form': '', 'product': SLUG, 'author': 'Bot', 'email': 'bot@example.com',
                                  'rating': '5', 'body': 'Nice'})
check('the old-style post is turned away', url.endswith('/shop/'), url[-30:])
check('and nothing was stored', reviews_src().count("'author' =>") == 0)
status, page, _ = get('/review/')
check('/review/ with no link shows no form', status == 200 and 'action="/review-send"' not in page)
check('and is noindex', 'noindex' in page)

print('\nAN ORDER SHIPS')
ref = place([(SLUG, '')])
check('an order is placed', ref != '', ref)
if ref: made.append(ref)
set_status(ref, 'shipped')
sweep()
check('not asked on the day it ships', not asked(ref))
backdate_shipped(ref, 8)
sweep()
check('asked once it is 8 days since Shipped', asked(ref), json.dumps(order(ref).get('review_request')))
check('and the history says so', any(e['what'].startswith('Review request') for e in order(ref)['events']))

# an order carried over from WooCommerce is never emailed
fake = dict(order(ref)); fake['reference'] = 'WC-99999'; fake.pop('review_request', None)
fake['imported'] = {'from': 'test', 'woo_id': 99999}
json.dump(fake, open(os.path.join(ORD, 'WC-99999.json'), 'w', encoding='utf-8'))
made.append('WC-99999')
sweep()
check('an imported shipped order is not emailed', not asked('WC-99999'))

late = place([(SLUG, '')], 'Lou Late', 'lou@example.com')
if late: made.append(late)
set_status(late, 'shipped')
backdate_shipped(late, 7 + 38 + 2)
sweep()
check('an order shipped past the window is not emailed', not asked(late))

settings(days=50, enable_reviews=True, review_approval=True)
check('a delay past 30 days is stored as 30',
      re.search(r"'review_request_days' => 30\b", open(SETTINGS, encoding='utf-8').read()) is not None)
settings(enable_reviews=True, review_approval=True)

print('\nTHE LINK')
mine = link(ref, SLUG)
_, page, _ = get(mine)
check('it opens the form', 'action="/review-send"' in page)

# With an Ads id on file (put back by tidy()), the product page loads the
# trackers and the review page must not: they record the full address.
src = open(SETTINGS, encoding='utf-8').read()
open(SETTINGS, 'w', encoding='utf-8', newline='').write(
    re.sub(r"'google_ads_id' => '[^']*'", "'google_ads_id' => 'AW-000000000'", src))
_, prod, _ = get('/product/' + SLUG + '/')
_, page, _ = get(mine)
check('trackers load on a product page (Ads id set)', 'track.js' in prod)
check('but not on the review page, so the link reaches no dashboard', 'track.js' not in page)
open(SETTINGS, 'w', encoding='utf-8', newline='').write(src)
check('named for the product', 'Submersible' in page)
check('signed "Sam D." by default', 'value="Sam D."' in page)

bad = dict(parts(mine))
bad['t'] = bad['t'][:-1] + ('0' if bad['t'][-1] != '0' else '1')
_, page, _ = get('/review/?' + urllib.parse.urlencode(bad))
check('one changed character: no form', 'action="/review-send"' not in page and 'not complete' in page)
_, page, _ = get('/review/?' + urllib.parse.urlencode({**parts(mine), 'p': OTHER}))
check('the same signature on another product: no form', 'action="/review-send"' not in page)
other = place([(OTHER, OTHER_OPT)], 'Ann Lee', 'ann@example.com')
if other: made.append(other)
_, page, _ = get('/review/?' + urllib.parse.urlencode({**parts(mine), 'o': other}))
check('the same signature on another order: no form', 'action="/review-send"' not in page)
_, _, url = post('/review-send', {**bad, 'author': 'X', 'body': 'forged', 'rating': '1'})
check('a forged link is refused by the endpoint', reviews_src().count("'author' =>") == 0, url[-40:])

print('\nWRITING IT')
_, _, url = post('/review-send', {**parts(mine), 'author': 'Sam D.', 'body': 'x', 'rating': '5',
                                  'website': 'http://spam.example'})
check('the honeypot is caught quietly', 'review=pending' in url and reviews_src().count("'author' =>") == 0)
_, _, url = post('/review-send', {**parts(mine), 'author': '', 'body': '', 'rating': '5'})
check('an empty review is sent back', 'state=incomplete' in url, url[-40:])
_, _, url = post('/review-send', {**parts(mine), 'author': 'Sam D.', 'rating': '4',
                                  'body': 'Held 8 bar all summer, no weeping at the clamps.'})
check('the review is accepted', 'review=pending' in url, url[-30:])
src = reviews_src()
check('stored as pending', "'status' => 'pending'" in src)
check('verified, and tied to the order', "'verified' => true" in src and f"'order' => '{ref}'" in src)
check("with the order's own address", "'email' => 'sam@example.com'" in src)
_, _, url = post('/review-send', {**parts(mine), 'author': 'Sam D.', 'rating': '1', 'body': 'Again'})
check('the same link cannot be used twice', reviews_src().count("'author' =>") == 1)
_, page, _ = get(mine)
check('and now says thank you instead of a form', 'already reviewed' in page and 'action="/review-send"' not in page)

print('\nMODERATING')
_, page, _ = get('/product/' + SLUG + '/')
check('not shown before approval', 'Held 8 bar' not in page and '"aggregateRating"' not in page)
_, html, _ = get('/admin/reviews')
rid = re.search(r'name="ids\[\]" value="([^"]+)"', html)
check('it is waiting in the admin', rid is not None and 'Held 8 bar' in html)
if rid:
    post('/admin/reviews', {'_token': token(html), 'one': 'approved:' + rid.group(1)})
_, page, _ = get('/product/' + SLUG + '/')
check('approved, it shows on the page', 'Held 8 bar' in page and 'Verified purchase' in page)
check('the rating reaches the structured data', '"ratingValue":"4"' in page and '"reviewCount":"1"' in page)

print('\nA CANCELLED ORDER')
set_status(other, 'cancelled')
_, page, _ = get(link(other, OTHER))
check('its link opens nothing', 'action="/review-send"' not in page and 'cancelled or refunded' in page)

print('\nTHE BUTTON')
third = place([(OTHER, OTHER_OPT)], 'Kim Ray', 'kim@example.com')
if third: made.append(third)
set_status(third, 'shipped')
_, html, _ = get('/admin/orders/' + third)
check('the order screen offers it', 'name="send_review_request"' in html)
post('/admin/orders/' + third, {'_token': token(html), 'send_review_request': '1'})
check('pressing it records an attempt', asked(third))

print('\nTIDY UP')
tidy()
check('the product page renders afterwards', get('/product/' + SLUG + '/')[0] == 200)
check('site fine on the defaults', get('/')[0] == 200)

print()
print(f'{len(FAILS)} FAILED: ' + ', '.join(FAILS) if FAILS else 'all checks passed')
sys.exit(1 if FAILS else 0)
