# Hello Cimaise Plugin

Simple example plugin demonstrating the Cimaise hooks system.

## Features

- Logs application initialization (debug level only)
- Logs album creation
- Prints a message in the site footer (off by default)

## Installation

Plugin is auto-loaded from `plugins/` directory. No manual installation needed.

## Usage

After activation:

1. **Frontend**: the message appears in the footer once `hello_enabled` is on
2. **Logs**: album creation is logged when `hello_log_level` is not `none`

## Hooks Used

- `cimaise_init` (action) - Application initialization
- `album_created` (action) - Album creation
- `frontend_footer` (action) - Print HTML in the site footer

## Configuration

The plugin reads three keys of the `settings` table. It has no settings page: to add one, print a form on the `admin_settings_after_form` action.

- `hello_enabled` (default `false`): show the footer message
- `hello_message` (default `"Powered by Hello Cimaise Plugin!"`): text of the message
- `hello_log_level` (default `none`): `none`, or `debug` to log events

## For Developers

This plugin serves as a **learning example** for:
- Basic plugin structure
- Hook registration patterns
- Filter vs Action usage
- Settings integration
- Error handling

Check the source code for inline comments and explanations.

## License

MIT

## Author

Cimaise Team
