<!--
  - SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
  - SPDX-License-Identifier: CC0-1.0
-->
# Microsoft OneDrive integration into Nextcloud

[![REUSE status](https://api.reuse.software/badge/github.com/nextcloud/integration_onedrive)](https://api.reuse.software/info/github.com/nextcloud/integration_onedrive)

🗔 OneDrive integration allows you to automatically import your files into Nextcloud.

**Note: This app does not work with OneDrive for Business**

### User settings

The account configuration and data migration happen in the "Data migration" user settings section.

### Admin settings

There also is a "Connected accounts" **admin** settings section that you must visit to configure a Microsoft Azure OAuth app to allow your Nextcloud users to authenticate to Microsoft services.

A single run of the file import job downloads 500 MB before it lets the next run continue. On a server where that is too much for one job, set another size in bytes:

```
occ config:app:set integration_onedrive import_batch_size --value 100000000 --lazy
```

When the process of an import batch is killed, the next batch goes on where it stopped. About five minutes after a batch started, the next cron run checks whether it is still alive. It takes over when the process of the batch is gone, or when the batch showed no sign of life for an hour.

In some cases the app cannot see that the batch is over, and waits for that hour:

- the server was restarted since the batch started
- the next cron run is on another machine or in another container than the batch was
- PHP cannot see other processes: `open_basedir` does not allow `/proc`, `/proc` is mounted with `hidepid`, or one of the functions `getmypid`, `gethostname` and `readlink` is disabled
- with AJAX or webcron, the batch ended, for example on a fatal error, but its web server process still runs

A batch that was killed during a download also leaves a lock on the file it was writing. The import then waits until that lock expires, after `filelocking.ttl` seconds, an hour by default.

To change the hour without a sign of life, in seconds:

```
occ config:app:set integration_onedrive import_job_timeout --value 1800 --lazy
```

Keep it well above the longest single step of a batch. A batch that works on one step for longer counts as dead, and a second one starts next to it. Two steps can take long:

- A request to OneDrive: 30 seconds for each attempt. When OneDrive throttles the import or is unavailable, up to three more attempts follow, each after the wait OneDrive asks for. That can add minutes.
- Writing a large file to an external or object storage, which can happen in one go after the download.

A higher value applies at once. A lower one applies to the batches that start after the change.

### Audit log

When the **admin_audit** app is enabled, the app writes these actions to the audit log. On Nextcloud 36 and later, the operation is in the `data.operation` field of the entry.

| Operation | Written when |
|---|---|
| `integration_onedrive.account.connected` | A user connected a OneDrive account with the "Connect to OneDrive" button in the "Data migration" personal settings section. |
| `integration_onedrive.account.disconnected` | A user disconnected their OneDrive account. |
| `integration_onedrive.admin_config.updated` | An admin changed a setting in the "Connected accounts" admin section. The value is written for "Use a popup to authenticate". For the client ID and the client secret, only the name of the setting is written. |
| `integration_onedrive.file_import.started` | A OneDrive file import was started for a user, from the personal settings or with `occ integration_onedrive:start-import`. The user ID and the target folder are written. |
| `integration_onedrive.calendar.imported` | A user imported a Microsoft calendar. The user ID and the name of the Nextcloud calendar are written. |
| `integration_onedrive.contacts.imported` | A user imported their Microsoft contacts. The user ID and the names of the Nextcloud address books are written. |

The app never writes tokens or secrets to the audit log. admin_audit itself writes every `occ` command with its arguments, so the `occ` commands of the app read the client secret and the tokens from the environment or ask for them:

```
ONEDRIVE_CLIENT_SECRET=... occ integration_onedrive:setup <client id> --secret-from-env
ONEDRIVE_REFRESH_TOKEN=... ONEDRIVE_ACCESS_TOKEN=... occ integration_onedrive:setup-user <user id> <account name> --tokens-from-env
```

Without the option, the command asks for them, with hidden input on a terminal. Giving them as arguments, as before, still works, but writes them to the audit log.

## **🛠️ State of maintenance**

While there are many things that could be done to further improve this app, the app is currently maintained with **limited effort**. This means:

- The main functionality works for the majority of the use cases
- We will ensure that the app will continue to work like this for future releases and we will fix bugs that we classify as 'critical'
- We will not invest further development resources ourselves in advancing the app with new features
- We do review and enthusiastically welcome community PR's

We would be more than excited if you would like to collaborate with us. We will merge pull requests for new features and fixes. We also would love to welcome co-maintainers.

If there is a strong business case for any development of this app, we will consider your wishes for our roadmap. Please [contact your account manager](https://nextcloud.com/enterprise/) to talk about the possibilities.
