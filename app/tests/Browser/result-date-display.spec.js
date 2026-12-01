import { test, expect } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { build } from 'esbuild';
import { nativeTableTemplates } from './helpers/native-table-templates.js';

let templates, component, styles;
const firstDate = '2026-11-08 15:04:00';
const secondDate = '2026-11-09 08:30:00';
const firstDisplay = '1405/08/17 15:04';
const secondDisplay = '1405/08/18 08:30';
const columns = [
    { key:'id', label:'ID', type:'number' },
    { key:'purchased_on', label:'Purchase date', type:'date', display_values:{[firstDate]:firstDisplay,[secondDate]:secondDisplay} },
    { key:'iso_text', label:'ISO text', type:'text' },
    { key:'active', label:'Active', type:'boolean' },
    { key:'amount', label:'Amount', type:'number' },
];
const result = {
    columns,
    rows:[
        {id:1,purchased_on:firstDate,iso_text:firstDate,active:true,amount:30},
        {id:2,purchased_on:secondDate,iso_text:'unchanged text',active:false,amount:20},
        {id:3,purchased_on:null,iso_text:'null date',active:null,amount:10},
        {id:4,purchased_on:'invalid date',iso_text:'invalid',active:true,amount:5},
    ],
    meta:{duration_ms:1,truncated:false,result_signature:'date-result'},
};

test.beforeAll(async () => {
    templates = nativeTableTemplates();
    const bundled = await build({
        stdin:{contents:
            "import { visualize, tableHtml, columnValueText } from './resources/js/analytics/ui.js';" +
            "import { chartCategoryLabel, chartColorEntries } from './resources/js/analytics/chart-style.js';" +
            "import { interactionMethods } from './resources/js/analytics/interactions.js';" +
            "import { rememberDateLabels, dateValueText } from './resources/js/analytics/result-values.js';" +
            "import { filterEnhancements } from './resources/js/analytics/filter-enhancements.js';" +
            "import { queryFilterValueLabel } from './resources/js/analytics/notebook-flow.js';" +
            "import { nativeFormMethods } from './resources/js/analytics/native-forms.js';" +
            "import { resultCsv } from './resources/js/analytics/export-csv.js';" +
            'globalThis.dateDisplayFixture = {visualize,tableHtml,columnValueText,chartCategoryLabel,chartColorEntries,interactionMethods,resultCsv,rememberDateLabels,dateValueText,filterEnhancements,queryFilterValueLabel,nativeFormMethods};',
            resolveDir:process.cwd(),sourcefile:'result-date-display-fixture.js'},
        bundle:true,write:false,format:'iife',loader:{'.css':'empty'},
    });
    component = bundled.outputFiles[0].text;
    const built = path.resolve('public/build');
    const manifest = JSON.parse(fs.readFileSync(path.join(built,'manifest.json'),'utf8'));
    const read = file => fs.readFileSync(path.join(built,file),'utf8');
    styles = ['../css/filament/support/support.css','../css/filament/forms/forms.css','../css/filament/filament/app.css'].map(read).join('\n') + '\n' + read(manifest['resources/css/panel-theme.css'].file) + '\n' + manifest['resources/js/analytics.js'].css.map(read).join('\n');
});

async function mount(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent('<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"></head><body><main id="analytics-studio"><div id="date-result"></div><div id="static-result"></div>' + templates + '</main></body></html>');
    await page.addStyleTag({content:styles + '\nbody{margin:0;padding:24px}#date-result{min-width:0;min-height:300px;width:100%}'});
    await page.addScriptTag({content:component});
    await page.evaluate(() => {
        window.renderDateResult = (value,display = 'table',settings = {}) => {
            window.dateResult = structuredClone(value); window.dateClicks = [];
            window.dateChart = window.dateDisplayFixture.visualize(document.getElementById('date-result'),window.dateResult,display,settings,(row,context) => {
                const {event,anchor,...data} = context;
                window.dateClicks.push({row,context:data});
            });
        };
    });
    return errors;
}

test('native result table displays typed dates while raw values, text, links and both search formats remain usable', async ({ page }, testInfo) => {
    const errors = await mount(page);
    await page.evaluate(value => window.renderDateResult(value),result);
    const dateCells = () => page.locator('#date-result tbody [data-column="purchased_on"]');
    await expect(dateCells()).toHaveText([firstDisplay,secondDisplay,'—','invalid date']);
    await expect(dateCells().first().locator('[data-native-cell-label]')).toHaveAttribute('dir','ltr');
    await expect(page.locator('#date-result tbody [data-column="iso_text"]').first()).toHaveText(firstDate);
    await expect(page.locator('#date-result tbody [data-column="active"]')).toHaveText(['بله','خیر','—','بله']);
    await dateCells().first().click();
    expect(await page.evaluate(() => window.dateClicks[0])).toMatchObject({row:{purchased_on:firstDate},context:{column_key:'purchased_on',row_index:0,result_signature:'date-result'}});
    const search = () => page.locator('#date-result [data-result-search]');
    await search().fill('1405/08/18');
    await expect(page.locator('#date-result tbody tr')).toHaveCount(1);
    await expect(dateCells()).toHaveText(secondDisplay);
    await search().fill(secondDate);
    await expect(page.locator('#date-result tbody tr')).toHaveCount(1);
    await expect(dateCells()).toHaveText(secondDisplay);
    await search().fill('');
    await expect(page.locator('#date-result tbody tr')).toHaveCount(4);
    const snapshot = await page.evaluate(() => structuredClone(window.dateResult));
    expect(snapshot).toEqual(result);
    await page.evaluate(() => { document.getElementById('static-result').innerHTML = window.dateDisplayFixture.tableHtml(window.dateResult); });
    await expect(page.locator('#static-result tbody [data-column="purchased_on"]').first()).toHaveText(firstDisplay);
    await page.screenshot({path:testInfo.outputPath('typed-jalali-native-table.png'),fullPage:true});
    await page.evaluate(value => window.renderDateResult(value,'table',{_cell_labels:(row,key) => key === 'purchased_on' && row.id === 1 ? 'Open order' : null}),result);
    await expect(dateCells().first()).toHaveText('Open order');
    expect(errors).toEqual([]);
});

test('remote native table refreshes date metadata and keeps page clicks raw', async ({ page }) => {
    const errors = await mount(page);
    const firstPage = {...result,columns:columns.map(column => column.type === 'date' ? {...column,display_values:{[firstDate]:firstDisplay}} : column),rows:[result.rows[0]],meta:{...result.meta,pagination:{page:1,page_size:10,total:12,search:'',sort:null}}};
    const nextPage = {...result,columns:columns.map(column => column.type === 'date' ? {...column,display_values:{[secondDate]:secondDisplay}} : column),rows:[result.rows[1]],meta:{...result.meta,result_signature:'date-page-2',pagination:{page:2,page_size:10,total:12,search:'',sort:null}}};
    await page.evaluate(({firstPage,nextPage}) => window.renderDateResult(firstPage,'table',{_fetch_page:async options => {window.datePageRequest=options; return structuredClone(nextPage);}}),{firstPage,nextPage});
    await expect(page.locator('#date-result tbody [data-column="purchased_on"]')).toHaveText(firstDisplay);
    await page.locator('#date-result [data-page="1"]').click();
    await expect(page.locator('#date-result tbody [data-column="purchased_on"]')).toHaveText(secondDisplay);
    expect(await page.evaluate(() => window.datePageRequest)).toMatchObject({page:2,page_size:10});
    await page.locator('#date-result tbody [data-column="purchased_on"]').click();
    expect(await page.evaluate(() => window.dateClicks.at(-1))).toMatchObject({row:{purchased_on:secondDate},context:{result_signature:'date-page-2',pagination:{page:2}}});
    expect(errors).toEqual([]);
});

test('pivot row and column headings are Jalali while dimension and measure clicks keep source values', async ({ page }) => {
    const errors = await mount(page);
    const pivot = {
        columns:[{key:'row_date',label:'Ordered',type:'date',display_values:{[firstDate]:firstDisplay,[secondDate]:secondDisplay}},
            {key:'column_date',label:'Shipped',type:'date',display_values:{[firstDate]:firstDisplay,[secondDate]:secondDisplay}},
            {key:'amount',label:'Amount',type:'number'}],
        rows:[{row_date:firstDate,column_date:secondDate,amount:30},{row_date:secondDate,column_date:firstDate,amount:20}],
        meta:{result_signature:'pivot-dates'},
    };
    await page.evaluate(value => window.renderDateResult(value,'pivot',{x:'row_date',split:'column_date',y:'amount',_dimension_keys:['row_date','column_date']}),pivot);
    await expect(page.locator('#date-result [data-pivot-row]')).toHaveText([firstDisplay,secondDisplay]);
    await expect(page.locator('#date-result [data-pivot-column]')).toHaveText([secondDisplay,firstDisplay]);
    await page.locator('#date-result [data-pivot-row="0"]').click();
    expect(await page.evaluate(() => window.dateClicks.at(-1))).toMatchObject({row:{row_date:firstDate,column_date:secondDate},context:{column_key:'row_date',row_index:0}});
    await page.locator('#date-result [data-pivot-column="0"]').click();
    expect(await page.evaluate(() => window.dateClicks.at(-1))).toMatchObject({row:{column_date:secondDate},context:{column_key:'column_date',row_index:0}});
    await page.locator('#date-result [data-pivot-cell][data-pivot-row-index="0"][data-pivot-column-index="0"]').click();
    expect(await page.evaluate(() => window.dateClicks.at(-1))).toMatchObject({row:{row_date:firstDate,column_date:secondDate,amount:30},context:{column_key:'amount'}});
    expect(await page.evaluate(() => window.dateResult)).toEqual(pivot);
    expect(errors).toEqual([]);
});

test('chart and stat labels and drill menus use displayed dates while CSV and color keys keep ISO values', async ({ page }) => {
    const errors = await mount(page);
    const chartResult = {...result,columns:columns.filter(column => ['purchased_on','amount'].includes(column.key)),rows:result.rows.slice(0,2)};
    for (const display of ['bar','line','area','pie','doughnut','funnel']) {
        await page.evaluate(({value,display}) => window.renderDateResult(value,display,{x:'purchased_on',y:'amount',points:true}),{value:chartResult,display});
        if (display === 'funnel') {
            await expect(page.locator('#date-result [data-funnel-row] > strong')).toHaveText([firstDisplay,secondDisplay]);
        } else {
            expect(await page.evaluate(() => window.dateChart.data.labels)).toEqual([firstDisplay,secondDisplay]);
            if (['pie','doughnut'].includes(display)) {
                const legend = await page.evaluate(() => window.dateChart.options.plugins.legend.labels.generateLabels(window.dateChart).map(item => item.text));
                expect(legend).toEqual([firstDisplay,secondDisplay]);
                expect(await page.evaluate(() => Object.keys(window.dateChart.$analyticsColors))).toContain(JSON.stringify(['category','purchased_on',firstDate]));
            }
        }
        expect(await page.evaluate(() => window.dateResult.rows)).toEqual(chartResult.rows);
    }
    await page.evaluate(value => window.renderDateResult(value,'number',{y:'purchased_on'}),chartResult);
    await expect(page.locator('#date-result .mb-stat-value')).toHaveText(firstDisplay);
    const drill = await page.evaluate(({firstDate,firstDisplay}) => {
        const html = window.dateDisplayFixture.interactionMethods.drillOptionsHtml.call({report:{display:'table',visualization_settings:{}}},{context:{type:'date',value:firstDate,display_value:firstDisplay,row_index:0,column_label:'Purchase date'},actions:[]},{column_key:'purchased_on'});
        const host = document.createElement('div'); host.innerHTML = html;
        return host.querySelector('small').textContent;
    },{firstDate,firstDisplay});
    expect(drill).toBe(firstDisplay);
    const csv = await page.evaluate(value => window.dateDisplayFixture.resultCsv(value),result);
    expect(csv).toContain(firstDate);
    expect(csv).toContain(secondDate);
    expect(csv).not.toContain(firstDisplay);
    expect(csv).not.toContain(secondDisplay);
    expect(csv.startsWith('\uFEFF')).toBe(true);
    expect(errors).toEqual([]);
});


test('date filters and SQL parameter chips use server Jalali labels while text and calendar parts remain typed', async ({ page }) => {
    const errors = await mount(page);
    const labels = await page.evaluate(() => {
        const fixture = window.dateDisplayFixture;
        fixture.rememberDateLabels({'2026-11-08':'1405/08/17','2026-11-09':'1405/08/18'});
        const filter = type => ({type,bindings:[{operator:'between'}]});
        const pill = (type,value) => fixture.filterEnhancements.filterValueLabel.call({},filter(type),value);
        const query = (type,value) => fixture.queryFilterValueLabel({operator:'eq',value},type);
        const source = {query_definition:{sql:'SELECT {{ordered}}, {{label}}',parameters:[{key:'ordered',type:'date',default:'2026-11-08'},{key:'label',type:'text',default:'2026-11-08'}]}};
        const host = document.createElement('div'); host.innerHTML=fixture.nativeFormMethods.nativeEditorHtml.call({report:source},{});
        let submitted;
        fixture.nativeFormMethods.nativeParameters.call({report:source,nativeForm:(kind,data,context,callback) => {submitted=callback;},queryUpdated:() => {}});
        submitted({parameters:[{key:'ordered',type:'date',date_default:'2026-11-09',required:true},{key:'label',type:'text',default:'2026-11-08',required:false}]});
        const filters = [{key:'date',type:'date',bindings:[{operator:'eq'}],settings:{}},{key:'text',type:'text',bindings:[{operator:'eq'}],settings:{}}];
        const root = document.createElement('div');
        const app = {root,view:'dashboard',dashboard:{filters},editing:false,filterValues:{date:'2027-03-21',text:'2027-03-21'},appliedValues:{date:null,text:null},filterValueLabel:fixture.filterEnhancements.filterValueLabel};
        root.innerHTML = filters.map(filter=>fixture.filterEnhancements.filterHtml.call(app,filter)).join('');
        const before = [...root.children].map(node=>node.className);
        fixture.rememberDateLabels({'2027-03-21':'1406/01/01'});
        fixture.filterEnhancements.refreshDateFilterLabels.call(app);
        return {updatedPill:root.querySelector('[data-key="date"].mb-filter-trigger span').textContent,textPill:root.querySelector('[data-key="text"].mb-filter-trigger span').textContent,preservesPending:JSON.stringify(before)===JSON.stringify([...root.children].map(node=>node.className)),date:pill('date','2026-11-08'),text:pill('text','2026-11-08'),range:pill('date',['2026-11-08','2026-11-09']),
            excluded:pill('date',{kind:'date_range',from:'2026-11-08',to:'2026-11-09',exclude:true}),
            dateQuery:query('date','2026-11-08'),textQuery:query('text','2026-11-08'),
            months:pill('date',{kind:'date_parts',part:'month',values:[1,12],exclude:false}),
            weekdays:pill('date',{kind:'date_parts',part:'day_of_week',values:[1,7],exclude:false}),
            queryMonth:fixture.queryFilterValueLabel({operator:'in',date_part:'month',value:[1,12]},'date'),
            queryWeekday:fixture.queryFilterValueLabel({operator:'in',date_part:'day_of_week',value:[1,7]},'date'),
            chips:[...host.querySelectorAll('.mb-native-variables .mb-chip')].map(node=>node.textContent),parameters:source.query_definition.parameters};
    });
    expect(labels).toMatchObject({updatedPill:'1406/01/01',textPill:'2027-03-21',preservesPending:true,date:'1405/08/17',text:'2026-11-08',range:'1405/08/17 تا 1405/08/18',excluded:'به‌جز 1405/08/17 تا 1405/08/18',
        dateQuery:'1405/08/17',textQuery:'2026-11-08',months:'فقط فروردین، اسفند',weekdays:'فقط شنبه، جمعه',
        queryMonth:'ماه‌های سال: فروردین، اسفند',queryWeekday:'روزهای هفته: شنبه، جمعه',chips:['{{ordered}} 1405/08/17','{{label}} 2026-11-08']});
    expect(labels.parameters).toEqual([{key:'ordered',type:'date',required:true,default:'2026-11-09'},{key:'label',type:'text',required:false,default:'2026-11-08'}]);
    expect(errors).toEqual([]);
});

test('native date sorting follows chronological instants across offsets and the Jalali year boundary', async ({ page }) => {
    const errors=await mount(page);
    const later='2026-03-20T23:30:00-02:00', earlier='2026-03-21T00:30:00+03:30', middle='2026-03-21T00:00:00Z';
    const value={columns:[{key:'ordered_at',label:'Ordered',type:'date',display_values:{[later]:'1405/01/01 01:30',[earlier]:'1404/12/29 21:00',[middle]:'1405/01/01 00:00'},sort_values:{[later]:Date.parse(later)/1000,[earlier]:Date.parse(earlier)/1000,[middle]:Date.parse(middle)/1000}}],
        rows:[{ordered_at:later},{ordered_at:earlier},{ordered_at:middle},{ordered_at:null}],meta:{result_signature:'sort-instants'}};
    await page.evaluate(value => {window.dateResult=structuredClone(value);window.dateDisplayFixture.visualize(document.getElementById('date-result'),window.dateResult,'table');},value);
    const cells=()=>page.locator('#date-result tbody [data-column="ordered_at"]');
    await page.locator('#date-result [data-table-sort="ordered_at"]').click();
    await expect(cells()).toHaveText(['—','1404/12/29 21:00','1405/01/01 00:00','1405/01/01 01:30']);
    expect(await cells().evaluateAll(nodes=>nodes.map(node=>Number(node.dataset.rowIndex)))).toEqual([3,1,2,0]);
    await page.locator('#date-result [data-table-sort="ordered_at"]').click();
    await expect(cells()).toHaveText(['1405/01/01 01:30','1405/01/01 00:00','1404/12/29 21:00','—']);
    expect(await cells().evaluateAll(nodes=>nodes.map(node=>Number(node.dataset.rowIndex)))).toEqual([0,2,1,3]);
    expect(await page.evaluate(()=>window.dateResult.rows)).toEqual(value.rows);
    expect(errors).toEqual([]);
});
