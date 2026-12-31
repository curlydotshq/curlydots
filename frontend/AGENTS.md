## Testing

Whenever you are done with implementing something in the frontend:

- Run the test suite
- Fix anything that fails
- Use the chrome mcp to open the frontend (start dev server if necessary) and manually test your new feature to make sure it works as required.

## Login

You can use the following credentials to log in to the local frontend:

- Email: local@curlydots.com
- Password: secret

## Code architecture

- Avoid vue components that are too big. By default extract modals, tables into their own files. If a component is getting too big, think about the best way to split it up and refactor it. Around ~400 lines is usually still okay for a .vue file, if it gets much larger than that you have to split it up.
- Extract non-ui specific logic into logic files at {moduleName}/logic/{logicArea}.ts
