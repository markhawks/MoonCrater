"""Read activation key metadata using the registration worker's Satellite identity."""

import json
import re
import sys

import yaml

from clean_host import matching_hosts, satellite_api


def reference(value):
    return [int(value['id']), value['name']] if value else None


def snapshot(key, organization):
    bindings = key.get('content_view_environments')
    if bindings:
        views = sorted(
            [reference(item['content_view']), reference(item['lifecycle_environment'])]
            for item in bindings
        )
    else:
        views = [[reference(key.get('content_view')), reference(key.get('environment'))]]
    return {
        'id': int(key['id']),
        'name': key['name'],
        'organization': organization,
        'views': views,
        'collections': sorted(reference(item) for item in key['host_collections']),
    }


def organization_id(request, organization):
    rows = request('/api/organizations', {'search': 'name = ' + json.dumps(organization)})['results']
    if len(rows) != 1 or rows[0]['name'] != organization:
        raise ValueError('Organization lookup failed')
    return rows[0]['id']


def organization_rows(request, path, org_id):
    for page in range(1, 101):
        response = request(path, {
            'organization_id': org_id, 'page': page, 'per_page': 100,
        })
        rows_on_page = response['results']
        yield from rows_on_page
        if not rows_on_page or page * int(response.get('per_page') or 100) >= int(response['subtotal']):
            return
    raise ValueError('Incomplete Satellite catalog')


def catalog(request, organization):
    rows = organization_rows(request, '/katello/api/activation_keys', organization_id(request, organization))
    keys = [snapshot(key, organization) for key in rows
            if re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_. -]{0,127}', key['name'])]
    return sorted(keys, key=lambda key: key['name'].casefold())


def host_collections(request, organization):
    org_id = organization_id(request, organization)
    collections = {
        int(row['id']): row['name']
        for row in organization_rows(request, '/katello/api/host_collections', org_id)
        if int(row['organization_id']) == int(org_id)
    }
    hosts = {}
    host_ids = set()
    for row in organization_rows(request, '/api/hosts', org_id):
        if int(row['organization_id']) != int(org_id):
            raise ValueError('Unexpected host organization')
        host_id = int(row['id'])
        if host_id in host_ids:
            raise ValueError('Duplicate host in Satellite catalog')
        host_ids.add(host_id)
        membership = sorted(set(int(item['id']) for item in row['host_collections']) & collections.keys())
        if not membership:
            continue
        content = row.get('content_facet_attributes') or {}
        bindings = content.get('content_view_environments') or [content]
        hosts[host_id] = {
            'hostname': row['name'],
            'ip': row.get('ip') or row.get('ip6'),
            'os': row.get('operatingsystem_name'),
            'location': row.get('location_name'),
            'kernel': (row.get('reported_data') or {}).get('kernel_version'),
            'last_checkin': (row.get('subscription_facet_attributes') or {}).get('last_checkin'),
            'views': [[(binding.get(field) or {}).get('name')
                       for field in ('content_view', 'lifecycle_environment')] for binding in bindings],
            'collections': membership,
        }
    return {'collections': collections, 'hosts': hosts, 'satellite_host_count': len(host_ids)}


def assign_collection(request, organization, hostname, name):
    org_id = organization_id(request, organization)
    hosts = matching_hosts(request, hostname, org_id)
    collections = request('/katello/api/host_collections', {
        'organization_id': org_id, 'search': 'name = ' + json.dumps(name), 'per_page': 2,
    })['results']
    if len(hosts) != 1 or hosts[0]['organization_id'] != org_id:
        return {'state': 'Host identity could not be verified on Satellite'}
    if len(collections) != 1 or collections[0]['name'] != name or collections[0]['organization_id'] != org_id:
        return {'state': 'Host Collection could not be verified on Satellite'}
    host_id = int(hosts[0]['id'])
    path = f"/katello/api/host_collections/{int(collections[0]['id'])}"
    if host_id in request(path)['host_ids']:
        return {'state': 'Already in collection; verified on Satellite'}
    request(path + '/add_hosts', method='PUT', body={'host_ids': [host_id]})
    return {'state': 'Added and verified on Satellite' if host_id in request(path)['host_ids']
            else 'Assignment requested but membership could not be verified'}


def main():
    try:
        profile_path, *args = sys.argv[1:]
        with open(profile_path, encoding='utf-8') as config:
            profile = yaml.safe_load(config)
        request = satellite_api(profile)
        organization = profile['satellite_organization']
        if len(args) == 3 and args[0] == '--assign-collection':
            result = assign_collection(request, organization, args[1], args[2])
        elif args == ['--host-collections']:
            result = host_collections(request, organization)
        elif args:
            key_id = int(args[0])
            result = snapshot(request(f'/katello/api/activation_keys/{key_id}'), organization)
        else:
            result = catalog(request, organization)
        print(json.dumps(result))
    except (OSError, ValueError, TypeError, KeyError, yaml.YAMLError):
        return 1
    return 0


if __name__ == '__main__':
    sys.exit(main())
