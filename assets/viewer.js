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

function showBlock(block) {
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
    map.children[block.tiles.findIndex(tile => tile.buildingCount === most)]?.click();
}

async function start() {
    const response = await fetch('/Terrain');
    if (!response.ok) throw new Error('Catalogue unavailable.');
    const data = await response.json();
    if (data.version !== 1) throw new Error('Unsupported catalogue version.');
    for (const block of data.blocks) {
        blocks.add(new Option(block.block + ' · ' + block.tiles.length + ' tiles'));
    }
    if (!blocks.length) {
        title.textContent = 'No blocks prepared';
        return;
    }
    blocks.onchange = () => showBlock(data.blocks[blocks.selectedIndex]);
    blocks.onchange();
}

start().catch(error => { title.textContent = error.message; });
