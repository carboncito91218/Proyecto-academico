// Único origen de datos: la API del portal (PostgreSQL).
import * as api from './http-adapter.js';
export const read = api.read;
export const execute = api.execute;
export const candidates = api.candidates;
