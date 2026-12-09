import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '../css/app.css';
import App from './App';
import { startBuildSync } from './lib/buildSync';

createRoot(document.getElementById('root') as HTMLElement).render(
    <StrictMode>
        <App />
    </StrictMode>,
);

// New release deployed: refresh quietly when the tab regains focus, so nobody keeps working on stale files.
startBuildSync(function refresh() {
    // Never throw away something the user is typing: wait while a dialog is open.
    if (document.querySelector('[role="dialog"]')) window.setTimeout(refresh, 30000);
    else window.location.reload();
});
