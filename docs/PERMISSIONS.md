# Hotel roles and permissions

Intended model: active user + active selected-hotel membership + effective action permission + relevant token/session constraints. Inspect EnsureHotelMember, EnsureHotelAdmin, EnsureHotelPermission, membership/role services and route middleware before changing grants.

- Platform administrator access is separate from hotel membership; no hotel membership is required for authorized platform operations. It must not be inherited by the initial hotel owner.
- Hotel creation establishes initial owner (is_owner) with protected administrative access. Auth and staff DTOs expose isOwner. Ordinary membership updates and custom-role assignments must not deactivate, demote or strip owner privileges.
- Hotel-specific role defaults and custom roles may delegate only permitted capabilities; protect sensitive staff/role management, owner and platform boundaries. Maintain dependencies between action and read permissions.
- Permission groups: Dashboard, Bookings, Calendar and Availability, Finances, Reports and Settings. Actual keys and default grants come from backend registry and middleware, not labels.
- Explicitly check both inherited admin middleware and per-route permissions; don't accidentally block authorized delegates or widen access to protected mutations.
- Permission changes require audited actor/target, optimistic conflict handling where implemented, and immediate effective access changes. Test revocations, role deletion/restore, cross-hotel attempts and direct API access.
- Initial owner access and some permission regressions currently fail CI at c21d7c5; see GO_LIVE_CHECKLIST.md. Do not weaken enforcement to hide failures.
