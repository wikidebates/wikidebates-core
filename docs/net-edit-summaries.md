# Net edit summaries

PageFormsWikidebates owns all automatic summary computation. Core declares
the supported form profiles and localized messages, and maintains only its
site-specific title controller, textarea presentation and quick-comment
buttons.

- The versioned PageForms context is required before rules are emitted.
- Known editorial forms get net summaries by default.
- Unknown forms, query/creation forms, incompatible versions and explicit
  opt-outs retain manual editing; they never start a second event generator.
- The explicit config switch `$wgWikidebatesNetEditSummaries = false;` disables
  automatic summaries. After legacy retirement it is **not** a switch back
  to the old generator. A code rollback requires a normal coordinated
  release that restores the prior implementation. No database migration
  or change to published comments is involved.
- Compatibility message keys are deliberately retained for other clients
  and older ResourceLoader caches until their independent uses are audited.

## Release evidence

The initial implementation was merged through Farm #501 and #510 and Core
#357. The combined FR/EN integration passed using actual pinned Vector
and the private pinned Minerva (private Minerva #28). The production
checkout was verified, the explicit opt-in enabled, and a contributor
reported successful operation. The anonymous activation audit found
the new ResourceLoader module on both wikis but editing access was not
available anonymously; do not describe that audit as a live publication
test. Confirm representative real contributions before merging retirement.

The audited inventory contains 98 form namespace pages, 60 configured
editorial profiles and 194 rule bindings. The 11 nonempty unconfigured
declarations had no legacy summary-zone markers; these include
creation, search, free-text, user, list and retired assessment forms.
Other declarations had no form tags. Resolved supported aliases remain
covered by the versioned PageForms context.
