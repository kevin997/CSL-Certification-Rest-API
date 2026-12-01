# Enable private Google Doc delivery for a training space

The shared Google service account can edit each document it is given Editor
access to. Only use it for the intended document, never for a folder or Shared
Drive. Keep General access **Restricted**. A customer receives an individual
Viewer invitation after KURSA verifies payment for the configured order.

## Instructor onboarding

1. From your Google account, share the exact Google Doc with
   `eshu-764@okenly-web-services.iam.gserviceaccount.com` as **Editor**. Keep the
   document restricted. If your organization blocks sharing, do not change
   the organization policy: ask your Drive administrator.
2. Ask KURSA support to verify your ownership of the document and connect it
   to the specific sales form and product in your training space.
3. After that connection is verified, open **Settings → Integrations →
   Marketing Automations → My workflows**, choose **Send a Google Doc after
   payment**, simulate with no sends, save and publish.
4. To disconnect, pause the workflow and ask support to remove the binding.
   Remove the service account in the Doc sharing settings. Google invitations
   already issued to named buyers are separate permissions.

## Platform operator

Do not treat a pasted Drive URL, a tenant-admin role, or the shared account's
canShare capability as proof of file ownership. Use documented verification
of the Google owner and their authorization to sell the document. For this
pilot accept only individually shared My Drive Docs with a verified owner.
Record the verification in the platform's privileged audit log. Do not put
Google private keys or buyer addresses in the binding.

Verify that the form and the product both belong to the requesting space, the
product is attached to the form, and the checkout total, listing currency and
product match the intended offer. Only one binding is supported per space.
One Google file ID cannot be bound to more than one space, including the
BootCamps legacy document. Never assign a previously claimed file to a different
space; retain the prior claim in the operator audit log even after revocation.

Set `PAID_GOOGLE_DRIVE_VERIFIED_SPACES_JSON` in production only with a JSON
array of verified bindings. Each binding has positive integer
`environment_id`, `sales_form_id`, `product_id`, `amount_minor` (the amount
in the KURSA database's smallest 0.01 storage unit, so 2500.00 stores as
250000), uppercase ISO `currency`, canonical Google `file_id`, and a new
32-character lowercase random hex `revision` (for example, generate it with
`openssl rand -hex 16`). Restart API and workers together before activation.
Duplicate IDs or invalid rows fail closed for the new list.

For a replacement or revocation, pause and verify the workflow is paused
before changing config. Roll out to all API and worker containers, then
require a fresh publication on the new binding. KURSA does not auto-publish
a workflow, send a test invitation, or share a document publicly.

See [Google's sharing capabilities](https://developers.google.com/workspace/drive/api/guides/manage-sharing).
