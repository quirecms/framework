# Security policy

## Reporting a vulnerability

**Please do not report security vulnerabilities through public GitHub issues, discussions or pull requests.**

Report them privately, in either of these ways:

- **Through GitHub:** go to the [Security tab](https://github.com/quirecms/framework/security) of this repository, and click **Report a vulnerability**.
- **By email:** write to [security@quirecms.com](mailto:security@quirecms.com).

Describe the issue. Include as much of the following as you can:

- the affected package (e.g. `quire/core`) and version or commit;
- the type of issue (e.g. SQL injection, cross-site scripting, authentication bypass);
- steps to reproduce, or a proof of concept;
- the impact, i.e. what an attacker could achieve.

Only the maintainers can see your report.

## What happens next

- We acknowledge your report within **3 working days**.
- We confirm or rule out the issue, and keep you updated while we work on a fix.
- We aim to release a fix within **90 days** of the report, sooner for critical issues.
- Once a fix is released, we publish a security advisory and credit you, unless you prefer to stay anonymous.

## Good-faith research

We don't take legal action against you, or ask anyone else to, for security research that follows these rules:

- Report what you find to us privately first.
- Test on your own installation. On yorvolabs.com and quirecms.com, use only your own accounts and data.
- Access only what you need to show the problem. Don't keep, change or share other people's data.
- Don't degrade the service: no denial-of-service, spam or social engineering.
- Give us reasonable time to fix the issue before you publish, normally 90 days. We'll agree a date with you.

If you're not sure whether something is covered, ask us at [security@quirecms.com](mailto:security@quirecms.com) before you test.

## Supported versions

Quire is in early development and hasn't had a stable release yet. Until 1.0, security fixes go only into the latest code on the `main` branch.

After 1.0, this section will list which release lines receive security fixes.

## Scope

This policy covers the code in this repository: `quire/core`, the first-party extensions and themes, and the Docker setup.

Vulnerabilities in third-party extensions should be reported to their authors. Vulnerabilities in Quire's dependencies (Symfony, Doctrine, FrankenPHP, PostgreSQL, …) should be reported to those projects. If you're not sure where an issue belongs, report it here and we'll help route it.
