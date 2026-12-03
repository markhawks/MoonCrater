"""Remove an approved stale inventory host and verify its absence in Satellite."""

import base64
import json
import re
import sys
import time
from datetime import datetime, timezone
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

import yaml


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def satellite_api(profile):
    base = profile['satellite_host'].rstrip('/')
    origin = urlsplit(base)
    if origin.scheme != 'https' or not origin.hostname or origin.username or origin.password or origin.query or origin.fragment:
        raise ValueError('Invalid Satellite API origin')
    raw_auth = f"{profile['satellite_user']}:{profile['satellite_password']}".encode()
    auth = 'Basic ' + base64.b64encode(raw_auth).decode('ascii')
    opener = build_opener(ProxyHandler({}), NoRedirect())

    def request(path, params=None, method='GET', allow_missing=False, body=None):
        url = base + path + ('?' + urlencode(params) if params else '')
        headers = {'Authorization': auth, 'Accept': 'application/json'}
        if body is not None:
            headers['Content-Type'] = 'application/json'
        req = Request(url, data=json.dumps(body).encode() if body is not None else None, method=method, headers=headers)
        try:
            with opener.open(req, timeout=8) as response:
                return json.load(response) if method == 'GET' else True
        except HTTPError as error:
            if allow_missing and error.code == 404:
                return None
            raise

    return request


def matching_hosts(request, hostname, organization_id):
    search = 'name = ' + json.dumps(hostname)
    result = request('/api/hosts', {'search': search, 'organization_id': organization_id, 'per_page': 2})
    rows = result['results']
    if result['subtotal'] != len(rows) or any(row['name'].lower() != hostname for row in rows):
        raise ValueError('Unexpected host search response')
    return rows


def clean_host(request, profile, hostname, wait=time.sleep, criterion='missing_metadata', cutoff=None):
    organizations = request('/api/organizations', {'search': 'name = ' + json.dumps(profile['satellite_organization'])})['results']
    if len(organizations) != 1 or organizations[0]['name'] != profile['satellite_organization']:
        return 'Satellite organization could not be verified'
    organization_id = organizations[0]['id']
    proxies = request('/api/smart_proxies', {'per_page': 1000})
    if proxies['subtotal'] != len(proxies['results']):
        return 'Satellite infrastructure could not be verified'
    protected = {urlsplit(profile['satellite_host']).hostname}
    protected.update(profile.get('capsule', {}).values())
    for proxy in proxies['results']:
        protected.update([proxy['name'], urlsplit(proxy.get('url') or '').hostname])
    protected_short = {name.lower().split('.')[0] for name in protected if isinstance(name, str)}
    if hostname.split('.')[0] in protected_short:
        return 'Satellite or Capsule is protected'

    rows = matching_hosts(request, hostname, organization_id)
    if not rows:
        return 'Already absent in Satellite'
    if len(rows) != 1 or rows[0]['organization_id'] != organization_id:
        return 'Satellite host identity is ambiguous'
    host_id = rows[0]['id']
    if type(host_id) is not int or host_id <= 0:
        return 'Satellite host identity could not be verified'
    path = f'/api/hosts/{host_id}'
    detail = request(path, allow_missing=True)
    if detail is None or detail['name'].lower() != hostname or detail['organization_id'] != organization_id:
        return 'Satellite host changed before removal'
    if criterion == 'missing_metadata':
        facet = detail.get('content_facet_attributes')
        if 'content_view' not in detail or not isinstance(facet, dict) or 'content_view_environments' not in facet:
            return 'Live Content View could not be verified'
        if detail['content_view'] or facet.get('content_view') or facet['content_view_environments']:
            return 'Skipped: Satellite reports a Content View'
    subscription = detail.get('subscription_facet_attributes')
    if subscription is not None and (not isinstance(subscription, dict) or 'last_checkin' not in subscription):
        return 'Live Last Check-in could not be verified'
    last_checkin = subscription['last_checkin'] if subscription else None
    if criterion == 'missing_metadata' and last_checkin:
        return 'Skipped: Satellite reports a Last Check-in'
    if criterion == 'unhealthy' and last_checkin is not None:
        if not isinstance(last_checkin, str):
            return 'Live Last Check-in could not be verified'
        value = last_checkin.strip()
        if value.upper() not in {'', 'N/A', 'N/D', 'NULL'}:
            try:
                checkin = datetime.fromisoformat(value.removesuffix(' UTC') + ('+00:00' if value.endswith(' UTC') else ''))
            except ValueError:
                return 'Live Last Check-in could not be verified'
            if checkin.tzinfo is None or cutoff is None:
                return 'Live Last Check-in could not be verified'
            if checkin >= cutoff:
                return 'Skipped: Satellite reports a recent or future Last Check-in'

    removed = request(path, method='DELETE', allow_missing=True)
    for attempt in range(5):
        if attempt:
            wait(2)
        if request(path, allow_missing=True) is None and not matching_hosts(request, hostname, organization_id):
            return 'Removed and verified in Satellite' if removed else 'Already absent in Satellite'
    return 'Removal requested but absence could not be verified'


def main():
    try:
        profile_path, hostname, *options = sys.argv[1:]
        criterion, cutoff = options if options else ('missing_metadata', None)
        if criterion not in {'missing_metadata', 'unhealthy'}:
            raise ValueError('Invalid cleaning criterion')
        cutoff = datetime.fromtimestamp(int(cutoff), timezone.utc) if cutoff is not None else None
        hostname = hostname.lower()
        if len(hostname) > 253 or not re.fullmatch(r'[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*', hostname):
            raise ValueError('Invalid hostname')
        with open(profile_path, encoding='utf-8') as config:
            profile = yaml.safe_load(config)
        print(clean_host(satellite_api(profile), profile, hostname, criterion=criterion, cutoff=cutoff))
    except HTTPError as error:
        print('Satellite denied the request' if error.code in {401, 403} else f'Satellite API returned HTTP {error.code}')
    except (OSError, ValueError, TypeError, KeyError, yaml.YAMLError):
        print('Satellite API response could not be verified')


if __name__ == '__main__':
    main()
