# Company medical-system entitlements

Company Permissions now includes **النظام الطبي** / **Medical system**.

- The medical-system checkbox opens or hides HIS for that company.
- Opening the medical-system control shows every HIS section so the company can receive all of them or only some.
- A disabled section is hidden from the company sidebar and blocked by direct URL.
- Company role permissions stay separate. A visible section still needs the matching `his.*` grant.
- Platform Super Admin keeps cross-company HIS visibility. That shell is not a tenant grant.
- Existing companies stay without HIS until the medical-system checkbox is saved.

HIS section keys are stored in `rateb_companies.modules` as `his` and `his:{slug}`.

## Platform Super Admin username

Creating a platform Super Admin with no company now includes a username. Login accepts that username and password. Email is optional on that form. Existing email login stays available.

The ERP migration `rateb-erp/migrations/305_platform_username.sql` adds `rateb_users.username`. Do not apply it on production without explicit approval.
