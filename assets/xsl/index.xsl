<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0" xmlns="http://www.w3.org/1999/xhtml" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <xsl:template match="/">
        <html lang="en">
            <head>
                <title>SnowGlobe terrain</title>
                <meta name="viewport" content="width=device-width, initial-scale=1" />
            </head>
            <body>
                <header>
                    <strong>SnowGlobe</strong>
                    Terrain explorer
                    <a href="/Terrain">Catalogue JSON</a>
                </header>
                <form id="request">
                    <label for="tile-id">UTM 33N tile</label>
                    <input id="tile-id" required="required" pattern="[0-9]{{6}}_[0-9]{{7}}" value="354500_5588250" />
                    <button type="submit">Load tile</button>
                    <span id="status" role="status" />
                </form>
                <main>
                    <section>
                        <label for="blocks">Saxony · 2 km blocks</label>
                        <select id="blocks" />
                        <div id="map" aria-label="Tile selector" />
                        <p>North up · Select a 250 m square. Empty squares have no prepared data.</p>
                    </section>
                    <section>
                        <label>UTM 33N · southwest corner</label>
                        <h1 id="tile">Loading…</h1>
                        <div id="preview" />
                        <p id="details" role="status" />
                        <nav id="links" />
                    </section>
                </main>
                <footer>Source: <a href="https://www.geodaten.sachsen.de/">GeoSN</a>, <a href="https://www.govdata.de/dl-de/by-2-0">dl-de/by-2-0</a>. Data adapted for SnowGlobe.
                </footer>
            </body>
        </html>
    </xsl:template>
</xsl:stylesheet>
