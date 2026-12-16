# Off-site backups

Status: design, 17 December 2026. For [#233](https://github.com/BendOrg/bms/issues/233). The procedures it changes are in the operations runbook, [`docs/operations.md`](../../operations.md) (the hosting document before #276 split it), sections "Backups" and "Copy backups off the server".

If the hosting account were lost tonight, through a mistake, a break-in or the host going out of business, we would lose everything since the last copy somebody took by hand. `bms:backup` already writes a good backup every night at 04:30 and before every deploy: a gzipped dump of the database and a tar of the uploaded files (policy PDFs, paper-sheet scans, board photos), kept for 30 days in `storage/backups/` on the same server. What is missing is a copy somewhere else, made without anyone having to remember. This design adds that copy, encrypted, in cloud storage, and says how we know it keeps working.

## What has to hold

Five things constrain the design.

1. The backups hold residents' personal data, so a copy that leaves the server must be unreadable to anyone but the committee, including the storage provider and anyone who breaks into the web server later.
2. A break-in on the web server must not be able to delete or overwrite the copies already taken. Destroying backups is the first thing ransomware does.
3. Removed people must age out of the copies as they do on the server, within 30 days (see "Removing a person's data" in the runbook).
4. The web server is shared cPanel hosting. We cannot install programs on it, and it runs PHP and cron and little else.
5. A copy that silently stopped working a month ago is the usual way backups fail, so a failure must reach a person.

`.env` and `APP_KEY` stay out of every copy, as today; they live in the committee's password manager.

## Why we changed the plan from a pull to a push

The runbook currently plans a pull: a machine the committee controls (a small computer or a NAS at Bend) downloads the backups every morning over SFTP and encrypts them with `age`. A pull is the strongest arrangement for point 2, because the web server holds no credentials for anywhere else. But nobody has such a machine yet, it would need someone to keep it running and patched, and when it stops (a power cut, a full disk, a move) the copies stop with it.

So we push instead: the web server encrypts each backup and uploads it to cloud storage. Points 1 and 2 still hold, because of the encryption and the bucket lock described below. Keeping the backups in Australia is not a requirement (ruled on 17 December 2026); since only encrypted files leave the server, the provider never holds readable personal data.

## Choosing a provider

We chose Cloudflare R2. Bend needs a Cloudflare account anyway, for Turnstile on the public forms, so the backups add no new company to depend on and no new login for the committee to look after. R2 is file storage in the style of Amazon S3 and speaks the same interface, so Laravel's S3 driver works with it by setting the endpoint (`https://<account id>.r2.cloudflarestorage.com`, region `auto`). It has the three features the design needs:

1. **API tokens limited to one bucket.** The web server gets a token that can read and write objects in the backup bucket and touches nothing else in the account. R2 has no write-only token, so the token can also read the copies; they are encrypted, so reading them gives nothing away.
2. **Lifecycle rules.** The bucket itself deletes files older than a set age, so no code of ours ever needs to delete.
3. **Bucket locks.** A lock rule makes every file in the bucket impossible to delete or overwrite until it is a set number of days old, whatever token asks. Only someone with the Cloudflare account login can change the rule.

The first 10 GB a month are free, and so are downloads, so at our size, a few hundred megabytes for 30 days of backups, it costs nothing. We also looked at Backblaze B2, which is just as free at our size and offers write-only keys, but it would be one more account; and at Amazon S3 in Sydney, which is the choice if Bend later wants the data kept in Australia.

## How a backup gets off the server

The nightly job, and the backup before each deploy, go on as today. After `bms:backup` has written the two files and checked them, it:

1. encrypts each file with the backup public key, writing `<name>.enc` next to it;
2. uploads both `.enc` files to the bucket under their names, for example `bms-20261217-043000.sql.gz.enc`;
3. deletes the local `.enc` files (the unencrypted backups stay on the server for 30 days as now);
4. writes an audit entry saying the copy was made, or that it failed and why in general terms, with the details in the log as the command already does for the dump.

A failed upload makes the command fail, so the existing `onFailure` hook (`ReportNightlyFailure`) mails `BMS_OPS_EMAIL`. The local backup is kept either way; a failed upload never stops a deploy, because the deploy needs the local backup, not the copy.

## Encryption

We encrypt with a key pair. The **public key** sits in the server's `.env` and can only encrypt. The **private key** never touches the server: it lives in the committee's password manager, with a printed copy kept somewhere safe. So someone who takes over the server can read tonight's database in place, but cannot read any copy already in the bucket, and the provider can read none of them.

PHP's built-in sodium extension does this without any program on the host. For each file we make a fresh random file key, encrypt the file with it in chunks (`sodium_crypto_secretstream_xchacha20poly1305`, so a large tar of photos never has to fit in memory), and seal the file key with the public key (`sodium_crypto_box_seal`) into the head of the `.enc` file. Decrypting reverses this with the private key. A new command, `bms:backup-key`, makes the key pair and prints both halves once; `bms:backup-decrypt <file>` decrypts a copy, run on the restorer's own machine with the private key given at a prompt, never stored.

If the private key is lost, every copy is unreadable, which is why it is kept in two places. Changing the key needs only a new public key in `.env`; the old private key must be kept until the last copy made with it has aged out, 30 days later.

## Keeping 30 days, and no longer

The bucket keeps each file for 30 days and then deletes it, by a lifecycle rule. That matches `backup_keep_days` on the server, so a removed person is gone from the copies at the same time as from the local backups. We considered keeping 90 days for safety, but that would break the promise in "Removing a person's data".

A bucket lock of 29 days also stops anyone deleting or overwriting a copy early, and the lifecycle rule deletes it on day 30, after the lock has run out. A committee member with the Cloudflare login can still remove the lock and delete a copy early if a removal ever requires it.

## What the server's key can do, and what it can't

The upload token is limited to the one bucket. A break-in on the web server can therefore read the copies, which are encrypted and useless without the private key, and add files (junk, at worst filling the free allowance), but cannot delete or overwrite a copy, because the bucket lock refuses it for every token. The token, the bucket name and the endpoint go into `.env` only, never into git, and into the password manager with the rest of `.env`.

## How we know it works

1. CI tests the round trip on every pull request: encrypt a backup with a test key pair, decrypt it, and compare, extending `scripts/test-backup-restore.sh`. The upload itself is tested against a fake S3 disk.
2. The Admin pages already warn when no backup has run lately; they warn the same way when no copy has been uploaded in the last two days.
3. The restore drill on staging (runbook, "Restore drill on staging") gains a last step: download a copy from the bucket with the account login, decrypt it with `bms:backup-decrypt`, and restore that.
4. Once a month someone checks that last night's copies are in the bucket and that one decrypts.

Staging holds made-up data only, so it gets no off-site copy, but staging is where the upload is tried first, with a bucket of its own.

## What we decided not to do

We considered emailing an encrypted backup to a committee mailbox, weekly or nightly. It needs no new account and its arrival shows the backups work, but attachments are usually limited to about 25 MB, which the tar of photos will outgrow; mail from shared hosting is sometimes silently dropped; and the mailbox would collect copies that nobody deletes after 30 days. It may come back later as a second, weekly copy of the database dump alone, if the committee wants one.

The pull from a committee machine stays possible as a second copy on top of this one, if Bend ever has a machine to run it.

## What the owner sets up

Once, about ten minutes, in the Cloudflare dashboard under R2:

1. Enable R2 on the account (it asks for a payment method even for the free allowance) and create a bucket for production and one for staging. Neither needs public access.
2. Give each bucket a lifecycle rule that deletes objects 30 days after upload, and a bucket lock rule that keeps objects for 29 days.
3. Create an R2 API token per bucket with "Object Read & Write" permission, limited to that bucket.
4. Put the token's access key ID and secret, the bucket name and the account's S3 endpoint into that environment's `.env`, and into the password manager.
5. Run `bms:backup-key` once, put the public key into production's `.env`, and the private key into the password manager and on paper.

## Changes to make

- `bms:backup`: encrypt and upload after a good backup; new settings in `config/bms.php` read from `.env` (`BACKUP_OFFSITE_*`, `BACKUP_PUBLIC_KEY`).
- New commands `bms:backup-key` and `bms:backup-decrypt`.
- The S3 driver for Laravel's filesystem (`league/flysystem-aws-s3-v3`), configured as a `backup_offsite` disk with R2's endpoint and region `auto`. We still have to check that the driver's upload does not fail against a locked bucket, for example by trying to set an object's visibility, which R2 does not support.
- `bms:check-config`: on production, refuse to deploy without the off-site settings.
- The Admin backup warning covers uploads.
- `docs/operations.md`: replace "Copy backups off the server" with this arrangement and the owner's steps, and add the decrypt step to the restore drill and to "Restoring a backup"; a line in `docs/decisions.md`.
