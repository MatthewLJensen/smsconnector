# Module signing (Convergent build)

This fork of SMS Connector is signed with the Convergent release key, the
same key as OpenProv and the Convergent Dashboard module. FreePBX shows it as
signed once a system trusts that key, which takes one command as root:

```sh
fwconsole smsconnector trust-key            # import the key and trust it
fwconsole smsconnector trust-key --status   # is it trusted?
fwconsole smsconnector trust-key --remove   # stop trusting it
```

`fwconsole convergent trust-key` and `fwconsole openprov trust-key` do the same
thing, so a system that already trusts the key for either needs nothing more.

Release key fingerprint:

```
E40F A5E8 A108 D1B8 2640  8E0D B63E 9EEE E8CD A76F
Matthew Jensen (FreePBX module releases) <matthewljensen@gmail.com>
```

The key is imported from `keys/release-signing-key.asc` in this module, and
only if its fingerprint matches the one pinned in `Signing.php`. See
convergent-connector's `SIGNING.md` for what trusting it changes.

## Releasing (maintainers)

Releases are made from `main`, which is Simon Telephonics' `release/16.0`
plus the Convergent changes. Versions are upstream's version plus `.N`
(`16.0.18.1`, `16.0.18.2`, ... then `16.0.19.1` after merging upstream 16.0.19).

```sh
git config core.hooksPath githooks   # once per clone
bin/module-sign release              # sign, tag v<version>, build dist/smsconnector-<version>.tgz and dist/update.json
git push fork main v<version>
gh release create v<version> dist/smsconnector-<version>.tgz dist/update.json
```

`sign` asks for the release key's passphrase every time and signs what is
committed. The `pre-push` hook refuses to push an unsigned or stale
`module.sig` to `main` or a `v*` tag.

`bin/module-sign`, `githooks/pre-push` and `Signing.php` are copies of
OpenProv's; keep them in step.
