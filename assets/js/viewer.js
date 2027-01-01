'use strict';

const blocks = document.getElementById('blocks');
const map = document.getElementById('map');
const title = document.getElementById('tile');
const photo = new Image();
photo.id = 'photo';
photo.alt = 'Selected aerial photograph';
document.getElementById('preview').append(photo);
photo.hidden = true;
const details = document.getElementById('details');
const links = document.getElementById('links');

function showBlock(block, selected) {
    const [east, north] = block.block.split('_').map(km => Number(km) * 1000);
    map.replaceChildren();
    for (const tile of block.tiles) {
        const url = layer => '/Terrain?' + new URLSearchParams({tile: tile.id, layer, revision: block.revision});
        const cell = document.createElement('button');
        cell.title = tile.id;
        cell.setAttribute('aria-label', tile.id);
        cell.style.gridColumn = 1 + (tile.east - east) / 250;
        cell.style.gridRow = 8 - (tile.north - north) / 250;
        cell.style.backgroundImage = 'url("' + url('image') + '")';
        cell.onclick = () => {
            map.querySelector('[aria-pressed=true]')?.setAttribute('aria-pressed', 'false');
            cell.setAttribute('aria-pressed', 'true');
            document.getElementById('tile-id').value = tile.id;
            title.textContent = tile.east + ' E · ' + tile.north + ' N';
            photo.src = url('image');
            photo.hidden = false;
            details.textContent = tile.buildingCount + ' buildings · ' + tile.noDataCount + ' missing height samples';
            links.replaceChildren();
            for (const [layer, caption] of Object.entries({height: 'Heights BIN', image: 'Photo JPG', buildings: 'Buildings JSON'})) {
                const link = document.createElement('a');
                link.href = url(layer);
                link.textContent = caption;
                link.download = tile.id + '-' + layer + '.' + caption.split(' ')[1].toLowerCase();
                links.append(link);
            }
        };
        map.append(cell);
    }
    title.textContent = 'No tiles in block';
    photo.hidden = true;
    details.textContent = '';
    links.replaceChildren();
    const most = Math.max(...block.tiles.map(tile => tile.buildingCount));
    map.children[block.tiles.findIndex(tile => selected ? tile.id === selected : tile.buildingCount === most)]?.click();
}

async function start(selected) {
    const response = await fetch('/Terrain');
    if (!response.ok) throw new Error('Catalogue unavailable.');
    const data = await response.json();
    if (data.version !== 1) throw new Error('Unsupported catalogue version.');
    blocks.replaceChildren();
    for (const block of data.blocks) {
        blocks.add(new Option(block.block + ' · ' + block.tiles.length + ' tiles'));
    }
    if (!blocks.length) {
        title.textContent = 'No blocks prepared';
        return;
    }
    blocks.onchange = () => showBlock(data.blocks[blocks.selectedIndex]);
    if (selected) {
        blocks.selectedIndex = data.blocks.findIndex(b => b.tiles.some(tile => tile.id === selected));
    }
    showBlock(data.blocks[blocks.selectedIndex], selected);
}

const form = document.getElementById('request');
form.onsubmit = async event => {
    event.preventDefault();
    const tile = document.getElementById('tile-id').value;
    const status = document.getElementById('status');
    const submit = form.querySelector('button');
    submit.disabled = true;
    try {
        status.textContent = 'Checking coverage…';
        const deadline = Date.now() + 600000;
        while (Date.now() < deadline) {
            const response = await fetch('/Terrain?' + new URLSearchParams({tile}));
            if (response.status === 202) {
                status.textContent = 'Preparing terrain for ' + tile + '…';
                const seconds = Number(response.headers.get('Retry-After')) || 3;
                await new Promise(resolve => setTimeout(resolve, seconds * 1000));
                continue;
            }
            if (response.status === 400) throw new Error('Use multiples of 250 metres.');
            if (response.status === 404) throw new Error('No coverage for this tile.');
            if (!response.ok) throw new Error('Terrain unavailable. Try again later.');
            await start(tile);
            status.textContent = '';
            return;
        }
        throw new Error('Still waiting. Try loading again later.');
    } catch (error) {
        status.textContent = error.message;
    } finally {
        submit.disabled = false;
    }
};

start().catch(error => { title.textContent = error.message; });
