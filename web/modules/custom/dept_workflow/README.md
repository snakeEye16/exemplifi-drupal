# Department Content Workflow Module

A Drupal 11 module for department-based content workflow with roles, notifications, and dashboard.

## Features
- User Roles: Author, Editor, Approver
- Department Taxonomy: HR, IT, Finance, Sales, Marketing
- Content Workflow: Draft → Review → Reviewed → Published
- Dashboard with two custom blocks
- Notification system with email/logging fallback
- Department-based access control

## Installation

1. Copy module to: `web/modules/custom/dept_workflow/`
2. Enable: `ddev drush en dept_workflow -y`
3. Clear cache: `ddev drush cr`

## Testing

### Create Test Users
```bash
ddev drush user:create author --password="password" --mail="author@test.com"
ddev drush user:role:add author author

ddev drush user:create editor --password="password" --mail="editor@test.com"
ddev drush user:role:add editor editor

ddev drush user:create approver --password="password" --mail="approver@test.com"
ddev drush user:role:add approver approver

# Set departments (replace X with term ID) & Enable notifications
Update all the user, set the field_department=X and field_content_notify=1
