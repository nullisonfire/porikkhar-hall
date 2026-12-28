import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import App from './App';
import './styles.css';
import { installClientErrorReporting } from './lib/client-errors';

installClientErrorReporting();

createRoot(document.getElementById('root')!).render(
  <StrictMode><App /></StrictMode>,
);
