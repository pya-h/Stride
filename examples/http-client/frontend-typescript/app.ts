import { createApiClient, createFetchTransport } from './generated/api.js';

const status = document.querySelector<HTMLParagraphElement>('#status');
const list = document.querySelector<HTMLUListElement>('#users');
const loadButton = document.querySelector<HTMLButtonElement>('#load');

if (!status || !list || !loadButton) {
  throw new Error('Browser example markup is incomplete');
}

const statusElement = status;
const listElement = list;
const loadButtonElement = loadButton;

const api = createApiClient({
  baseUrl: '',
  transport: createFetchTransport(),
});

async function loadUsers(): Promise<void> {
  statusElement.textContent = 'Loading...';
  listElement.replaceChildren();

  const payload = await api.listUsers();
  for (const user of payload.users ?? []) {
    const item = document.createElement('li');
    item.textContent = `${user.id}: ${user.name}`;
    listElement.append(item);
  }
  statusElement.textContent = `${payload.users?.length ?? 0} users loaded`;
}

loadButtonElement.addEventListener('click', () => {
  loadUsers().catch((error: unknown) => {
    statusElement.textContent = error instanceof Error ? error.message : String(error);
  });
});
