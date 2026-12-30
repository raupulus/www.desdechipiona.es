<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0"
                xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
                xmlns:atom="http://www.w3.org/2005/Atom">
    <xsl:output method="html" version="1.0" encoding="UTF-8" indent="yes" />
    <xsl:template match="/">
        <html lang="es">
            <head>
                <meta charset="utf-8" />
                <meta name="viewport" content="width=device-width, initial-scale=1" />
                <title><xsl:value-of select="/rss/channel/title" /> — Canal RSS</title>
                <style>
                    * { box-sizing: border-box; }
                    body {
                        margin: 0;
                        font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                        background: #f5f5f4;
                        color: #0f172a;
                        line-height: 1.6;
                    }
                    header {
                        background: linear-gradient(135deg, #020617 0%, #0f172a 60%, #1e1b4b 100%);
                        color: #f8fafc;
                        border-bottom: 4px solid #c2410c;
                        padding: 2.25rem 1.25rem;
                    }
                    .wrap {
                        max-width: 880px;
                        margin: 0 auto;
                    }
                    .back {
                        display: inline-block;
                        color: #fcd34d;
                        font-size: 0.85rem;
                        font-weight: 700;
                        text-decoration: none;
                        margin-bottom: 0.75rem;
                    }
                    .back:hover { text-decoration: underline; }
                    h1 {
                        margin: 0 0 0.5rem;
                        font-family: Georgia, "Times New Roman", serif;
                        font-size: 1.9rem;
                        line-height: 1.2;
                    }
                    .subtitle {
                        margin: 0;
                        color: #cbd5e1;
                        font-size: 0.95rem;
                    }
                    main {
                        padding: 2rem 1.25rem 3.5rem;
                    }
                    .info-box {
                        background: #ffffff;
                        border: 1px solid #cbd5e1;
                        border-left: 4px solid #c2410c;
                        border-radius: 14px;
                        padding: 1.25rem 1.4rem;
                        margin-bottom: 1.75rem;
                    }
                    .info-box p {
                        margin: 0 0 0.75rem;
                        font-size: 0.92rem;
                        color: #334155;
                    }
                    .feed-url {
                        display: block;
                        background: #f8fafc;
                        border: 1px solid #cbd5e1;
                        border-radius: 8px;
                        padding: 0.55rem 0.75rem;
                        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
                        font-size: 0.85rem;
                        color: #0f172a;
                        word-break: break-all;
                    }
                    .filters {
                        display: flex;
                        flex-wrap: wrap;
                        gap: 0.5rem;
                        margin-top: 0.9rem;
                    }
                    .filters a {
                        display: inline-block;
                        padding: 0.35rem 0.75rem;
                        border-radius: 999px;
                        border: 1px solid #cbd5e1;
                        background: #f8fafc;
                        color: #0f172a;
                        text-decoration: none;
                        font-size: 0.8rem;
                        font-weight: 700;
                    }
                    .filters a:hover {
                        border-color: #c2410c;
                        color: #c2410c;
                    }
                    .section-title {
                        font-family: Georgia, "Times New Roman", serif;
                        font-size: 1.3rem;
                        margin: 0 0 1rem;
                        color: #020617;
                    }
                    .items {
                        display: grid;
                        gap: 1rem;
                    }
                    article {
                        background: #ffffff;
                        border: 1px solid #e2e8f0;
                        border-radius: 14px;
                        padding: 1.25rem 1.4rem;
                    }
                    .meta {
                        display: flex;
                        flex-wrap: wrap;
                        align-items: center;
                        gap: 0.6rem;
                        font-size: 0.78rem;
                        color: #64748b;
                        margin-bottom: 0.45rem;
                    }
                    .badge {
                        background: #ffedd5;
                        color: #9a3412;
                        font-weight: 700;
                        padding: 0.15rem 0.55rem;
                        border-radius: 6px;
                    }
                    article h2 {
                        margin: 0 0 0.45rem;
                        font-family: Georgia, "Times New Roman", serif;
                        font-size: 1.15rem;
                        line-height: 1.35;
                    }
                    article h2 a {
                        color: #0f172a;
                        text-decoration: none;
                    }
                    article h2 a:hover {
                        color: #c2410c;
                        text-decoration: underline;
                    }
                    article p {
                        margin: 0;
                        font-size: 0.92rem;
                        color: #334155;
                    }
                </style>
            </head>
            <body>
                <header>
                    <div class="wrap">
                        <a class="back">
                            <xsl:attribute name="href"><xsl:value-of select="/rss/channel/link" /></xsl:attribute>
                            ← Volver a <xsl:value-of select="/rss/channel/title" />
                        </a>
                        <h1>Canal RSS · <xsl:value-of select="/rss/channel/title" /></h1>
                        <p class="subtitle"><xsl:value-of select="/rss/channel/description" /></p>
                    </div>
                </header>
                <main>
                    <div class="wrap">
                        <div class="info-box">
                            <p>
                                <strong>¿Qué es esto?</strong> Es un canal <strong>RSS 2.0</strong> para seguir las nuevas noticias, fichas documentales y refranes sin algoritmos ni redes sociales. Copia esta dirección y pégala en tu lector RSS (Feedly, FreshRSS, Thunderbird, NetNewsWire, Inoreader…):
                            </p>
                            <code class="feed-url"><xsl:value-of select="/rss/channel/atom:link/@href" /></code>
                            <div class="filters">
                                <a href="/feed.xml">Todo</a>
                                <a href="/feed.xml?type=news">Noticias</a>
                                <a href="/feed.xml?type=pages">Archivo Documental</a>
                                <a href="/feed.xml?type=proverbs">Refranero Popular</a>
                            </div>
                        </div>

                        <h2 class="section-title">Últimas publicaciones (<xsl:value-of select="count(/rss/channel/item)" />)</h2>
                        <div class="items">
                            <xsl:for-each select="/rss/channel/item">
                                <article>
                                    <div class="meta">
                                        <xsl:if test="category != ''">
                                            <span class="badge"><xsl:value-of select="category" /></span>
                                        </xsl:if>
                                        <span><xsl:value-of select="pubDate" /></span>
                                    </div>
                                    <h2>
                                        <a>
                                            <xsl:attribute name="href"><xsl:value-of select="link" /></xsl:attribute>
                                            <xsl:value-of select="title" />
                                        </a>
                                    </h2>
                                    <xsl:if test="description != ''">
                                        <p><xsl:value-of select="description" /></p>
                                    </xsl:if>
                                </article>
                            </xsl:for-each>
                        </div>
                    </div>
                </main>
            </body>
        </html>
    </xsl:template>
</xsl:stylesheet>
