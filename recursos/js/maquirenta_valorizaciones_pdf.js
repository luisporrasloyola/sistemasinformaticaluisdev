const button = document.getElementById('valuationPdf');

if (button) {
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            if (!window.PDFLib) {
                await new Promise((resolve, reject) => {
                    const script = document.createElement('script');
                    script.src = new URL('../vendor/pdf-lib/pdf-lib.min.js', import.meta.url).href;
                    script.onload = resolve;
                    script.onerror = () => reject(new Error('No se pudo cargar el generador PDF.'));
                    document.head.append(script);
                });
            }
            const { PDFDocument, StandardFonts, rgb } = window.PDFLib;
            const pdf = await PDFDocument.create();
            const font = await pdf.embedFont(StandardFonts.Helvetica);
            const bold = await pdf.embedFont(StandardFonts.HelveticaBold);
            const images = await Promise.all(['encabezado.png', 'piedepagina.png'].map(async name => {
                const response = await fetch(new URL(`../../img/${name}`, import.meta.url));
                if (!response.ok) throw new Error('No se pudieron cargar las imágenes del reporte.');
                return pdf.embedPng(await response.arrayBuffer());
            }));
            const titles = {ventanilla: 'ALQUILER DE EQUIPOS - VENTANILLA', santa_rosa: 'ALQUILER DE EQUIPOS - SANTA ROSA', consolidado: 'ALQUILER DE EQUIPOS - VENTANILLA Y SANTA ROSA'};
            const title = titles[button.dataset.site] || titles.ventanilla;
            pdf.setTitle(title);
            const panel = document.getElementById('valuationPanel');
            const clientSelect = document.getElementById('valuationClient');
            const client = clientSelect?.selectedOptions[0];
            const clientName = clientSelect?.value ? client.textContent.trim() : '—';
            const clientRuc = clientSelect?.value ? (client.dataset.ruc || '—') : '—';
            const contact = clientSelect?.value ? ([client.dataset.contact, client.dataset.phone].filter(Boolean).join(' · ') || '—') : '—';
            const formatDate = value => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? value.split('-').reverse().join('/') : '—';
            const period = `${formatDate(panel.dataset.periodStart)} al ${formatDate(panel.dataset.periodEnd)}`;
            const width = 595.28, height = 841.89, margin = 24;
            const black = rgb(0, 0, 0), border = rgb(.35, .35, .35), gray = rgb(.9, .9, .9);
            let page, y;
            const safe = value => String(value ?? '').replace(/[\r\n\t]+/g, ' ').replace(/[^\x20-\xFF]/g, '-');
            const fit = (value, size, max, selectedFont = font) => {
                let text = safe(value);
                while (text.length && selectedFont.widthOfTextAtSize(text, size) > max) text = text.slice(0, -1);
                return text;
            };
            const draw = (text, x, baseline, size = 7, selectedFont = font, max = width) => page.drawText(fit(text, size, max, selectedFont), {x, y: baseline, size, font: selectedFont, color: black});
            const line = (x1, y1, x2, y2) => page.drawLine({start:{x:x1,y:y1}, end:{x:x2,y:y2}, thickness:.5, color:border});
            const extraNames = [...panel.querySelectorAll('[data-extra-field-name]')].map(item => item.textContent.trim());
            const proportions = [49,80,67,...extraNames.map(() => 60),47,61,62,63,64,49,53,68];
            const supervisorIndex = 7 + extraNames.length;
            const columns = proportions.map(value => value * (width - 2 * margin) / proportions.reduce((a,b) => a+b, 0));
            const labels = ['Fecha','Equipo','Movilización y desmovilización',...extraNames,'Horas de trabajo','Costo por hora del equipo','Costo hora supervisor + RT','Costo por día del equipo','Costo día supervisor + RT','Descuento','Total','Observaciones'];
            const tableWidth = columns.reduce((a,b) => a+b, 0);
            const wrap = (value, size, max, selectedFont = font) => {
                const words = safe(value).trim().split(/\s+/).filter(Boolean);
                const lines = [];
                let current = '';
                for (const word of words) {
                    const candidate = current ? current + ' ' + word : word;
                    if (selectedFont.widthOfTextAtSize(candidate, size) <= max) { current = candidate; continue; }
                    if (current) lines.push(current);
                    current = '';
                    for (const character of word) {
                        if (current && selectedFont.widthOfTextAtSize(current + character, size) > max) { lines.push(current); current = ''; }
                        current += character;
                    }
                }
                if (current) lines.push(current);
                return lines.length ? lines : [''];
            };
            const tableHeader = () => {
                const lines = labels.map((label,i) => wrap(label, 5.5, columns[i]-6, bold));
                const headerHeight = Math.max(20, Math.max(...lines.map(item => item.length)) * 6.5 + 7);
                page.drawRectangle({x:margin,y:y-headerHeight,width:tableWidth,height:headerHeight,color:gray,borderColor:border,borderWidth:.7});
                let x=margin;
                columns.forEach((w,i) => { lines[i].forEach((text,n) => draw(text,x+3,y-8-n*6.5,5.5,bold,w-6)); x+=w; if(i<columns.length-1) line(x,y,x,y-headerHeight); });
                y-=headerHeight;
            };
            const newPage = first => {
                page = pdf.addPage([width,height]);
                const [header, footer] = images;
                const hh=width*header.height/header.width, fh=width*footer.height/footer.width;
                page.drawImage(header,{x:0,y:height-hh,width,height:hh});
                page.drawImage(footer,{x:0,y:0,width,height:fh});
                ['www.lifemaquinarias.com', 'Av. Nicolas Ayllon 2941 El Agustino'].forEach((text, index) => {
                    const size = 7.5;
                    draw(text, (width-font.widthOfTextAtSize(text,size))/2, fh+(index === 0 ? 16 : 5), size);
                });
                y=height-hh-18;
                const size=10; draw(title,(width-bold.widthOfTextAtSize(title,size))/2,y,size,bold);
                y-=12;
                if(first){
                    page.drawRectangle({x:margin,y:y-48,width:tableWidth,height:48,borderColor:border,borderWidth:.6});
                    line(margin+tableWidth*.6,y,margin+tableWidth*.6,y-48);
                    ['Cliente:','RUC - Cliente:','Contacto:','Período:'].forEach((label,i)=>draw(label,margin+5,y-9-i*10,6,bold));
                    [clientName,clientRuc,contact,period].forEach((value,i)=>draw(value,margin+72,y-9-i*10,6,font,tableWidth*.6-78));
                    draw('Proveedor:',margin+tableWidth*.6+5,y-9,6,bold);
                    draw('LIFE EQUIPOS INDUSTRIALES SAC',margin+tableWidth*.6+50,y-9,6,font,tableWidth*.4-55);
                    draw('RUC:',margin+tableWidth*.6+5,y-25,6,bold);
                    draw('20603633441',margin+tableWidth*.6+50,y-25,6,font,tableWidth*.4-55);
                    y-=56;
                }
                tableHeader();
            };
            newPage(true);
            let count=0;
            for(const header of panel.querySelectorAll('[data-valuation-date]')) {
                if(header.hidden) continue;
                const group=[...panel.querySelectorAll('.valuation-equipment')].filter(row=>row.dataset.group===header.dataset.valuationDate);
                const visible=group.filter(row=>!row.hidden);
                const shared=group.find(row=>row.querySelector('[data-day-total]'));
                if(!visible.length || !shared) continue;
                const supervisorX = margin + columns.slice(0, supervisorIndex).reduce((sum, column) => sum + column, 0);
                let supervisorTop = y;
                const drawSupervisorCell = () => {
                    const cellHeight = supervisorTop - y;
                    if (cellHeight <= 0) return;
                    page.drawRectangle({x:supervisorX,y,width:columns[supervisorIndex],height:cellHeight,color:rgb(.965,.965,.965),borderColor:border,borderWidth:.5});
                    const value = shared.querySelector('[data-supervisor-cost]')?.value || '';
                    draw(value, supervisorX + 3, y + cellHeight / 2 - 2, 6, font, columns[supervisorIndex] - 6);
                };
                for(const [index,row] of visible.entries()) {
                    const text=selector=>row.querySelector(selector)?.value || '';
                    const sharedText=selector=>index===0 ? (shared.querySelector(selector)?.value || '') : '';
                    const cells=[row.cells[2].textContent,row.dataset.equipment,text('[data-mobilization]'),...[...row.querySelectorAll('[data-extra-field]')].map(input => input.value),text('[data-hours]'),text('[data-equipment-rate]'),text('[data-supervisor-rate]'),text('[data-equipment-cost]'),'',sharedText('[data-discount]'),sharedText('[data-day-total]'),sharedText('[data-observations]')];
                    const lines=cells.map((cell,i)=>wrap(cell,6,columns[i]-6));
                    const rowHeight=Math.max(14,Math.max(...lines.map(item=>item.length))*7+6);
                    if(y-rowHeight<width*images[1].height/images[1].width+30) {
                        drawSupervisorCell();
                        newPage(false);
                        supervisorTop = y;
                    }
                    page.drawRectangle({x:margin,y:y-rowHeight,width:tableWidth,height:rowHeight,color:rgb(.965,.965,.965),borderColor:border,borderWidth:.5});
                    let x=margin; lines.forEach((items,i)=>{items.forEach((item,n)=>draw(item,x+3,y-9-n*7,6,font,columns[i]-6)); x+=columns[i]; if(i<columns.length-1) line(x,y,x,y-rowHeight);});
                    y-=rowHeight; count++;
                }
                drawSupervisorCell();
            }
            if (!count) { draw('No hay registros visibles para la selección.',margin+4,y-14,8); y-=20; }
            if(y<105) newPage(false);
            const totalText = 'Total: ' + (document.getElementById('valuationMonthTotal')?.textContent || '');
            draw(totalText, margin + tableWidth - bold.widthOfTextAtSize(safe(totalText), 8) - 4, y-16, 8, bold, tableWidth-8);
            const bytes=await pdf.save();
            const url=URL.createObjectURL(new Blob([bytes],{type:'application/pdf'}));
            const link=document.createElement('a'); link.href=url; link.download=`valorizaciones_${button.dataset.site}.pdf`; link.click();
            setTimeout(()=>URL.revokeObjectURL(url),60000);
        } catch (error) {
            alert(error.message || 'No se pudo generar el PDF.');
        } finally { button.disabled=false; }
    });

    // El enlace de una aprobación carga primero su período y luego usa el PDF existente.
    const url = new URL(window.location.href);
    if (url.searchParams.get('pdf_interno') === '1') {
        url.searchParams.delete('pdf_interno');
        history.replaceState(history.state, '', url);
        if (!button.disabled) button.click();
    }
}
